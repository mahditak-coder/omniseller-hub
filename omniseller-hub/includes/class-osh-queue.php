<?php
/**
 * Stable job queue processing, retries/reconciliation, channel sync queueing and resumable task handlers.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Queue
{
    /** Persists a job and schedules it; returns 0 when it cannot be stored. */
    public static function enqueue(string $channel, string $action, array $payload = [], string $dedupeKey = '', int $excludeJobId = 0): int
    {
        global $wpdb;
        if ($channel === '' || $action === '') {
            return 0;
        }
        $table = OSH_Plugin::table('jobs');
        $key = $dedupeKey !== '' ? substr($dedupeKey, 0, 191) : '';
        if ($key !== '') {
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE active_dedupe_key = %s AND id <> %d ORDER BY id ASC LIMIT 1",
                $key,
                $excludeJobId
            ));
            if ($existing) {
                $existingStatus = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d", $existing));
                if ($existingStatus === 'pending') {
                    self::scheduleJob($existing, 1);
                }
                return $existing;
            }
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $data = [
                'created_at' => current_time('mysql'),
                'channel_key' => $channel,
                'action' => $action,
                'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
                'status' => 'pending',
                'attempts' => 0,
                'updated_at' => current_time('mysql'),
                'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
                'actor_id' => get_current_user_id(),
                'dedupe_key' => $key
            ];
            $formats = ['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s'];
            if ($key !== '') {
                $data['active_dedupe_key'] = $key;
                $formats[] = '%s';
            }
            $suppress = $wpdb->suppress_errors(true);
            $inserted = $wpdb->insert($table, $data, $formats);
            $wpdb->suppress_errors($suppress);
            if ($inserted) {
                $id = (int) $wpdb->insert_id;
                if (function_exists('as_enqueue_async_action')) {
                    as_enqueue_async_action('osh_process_job', [$id], 'omniseller-hub');
                } else {
                    // Never run inline: callers record queued/pending state after
                    // enqueue() and would otherwise overwrite a terminal result.
                    self::scheduleJob($id, 1);
                }
                return $id;
            }
            if ($key === '') {
                return 0;
            }
            // The unique active key won a concurrent insert; return that job.
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE active_dedupe_key = %s AND id <> %d ORDER BY id ASC LIMIT 1",
                $key,
                $excludeJobId
            ));
            if ($existing) {
                $existingStatus = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d", $existing));
                if ($existingStatus === 'pending') {
                    self::scheduleJob($existing, 1);
                }
                return $existing;
            }
            // It may have completed between the failed insert and this lookup; retry once.
        }
        return 0;
    }

    public static function scheduleJob(int $id, int $delay): void
    {
        $args = [$id];
        $when = time() + max(1, $delay);
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('osh_process_job', $args, 'omniseller-hub')) {
                as_schedule_single_action($when, 'osh_process_job', $args, 'omniseller-hub');
            }
            return;
        }
        if (!wp_next_scheduled('osh_process_job', $args)) {
            wp_schedule_single_event($when, 'osh_process_job', $args);
        }
    }

    /**
     * Claims and executes exactly one job; a second worker cannot claim it.
     * Ambiguous network failures are never resent automatically.
     */
    public static function processJob(int $id): void
    {
        global $wpdb;
        $table = OSH_Plugin::table('jobs');
        // Per-job advisory lock is connection-owned and always released in finally.
        // The row claim below is the durable TTL lease (stale after 900s via recoverJobs).
        $jobLock = OSH_DB::acquireLock('job_' . $id, max(0, (int) apply_filters('osh_job_lock_timeout', 5)));
        if ($jobLock === '') {
            return;
        }
        try {
            $now = current_time('mysql');
            $claimed = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'running', attempts = attempts + 1, updated_at = %s WHERE id = %d AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)",
                $now,
                $id,
                $now
            ));
            if ($claimed !== 1) {
                return;
            }
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
            if (!$job) {
                return;
            }
            if ((string) $job->external_id !== '') {
                $wpdb->update($table, ['status' => 'done', 'active_dedupe_key' => null, 'next_attempt_at' => null, 'updated_at' => current_time('mysql')], ['id' => $id, 'status' => 'running'], ['%s', '%s', '%s', '%s'], ['%d', '%s']);
                return;
            }
            $payload = json_decode((string) $job->payload, true) ?: [];
            $connector = OSH_Connector_Registry::get($job->channel_key);
            $actionCapability = match ($job->action) {
                'publish_product' => 'push_product',
                'sync_product', 'unpublish_product' => $job->action,
                'announce_campaign', 'announce_campaign_edit' => 'push_announcement',
                default => '',
            };
            $result = ['ok' => false, 'error' => __('اقدام ناشناخته: ', 'omniseller-hub') . $job->channel_key . '/' . $job->action, 'retryable' => false];
            if ($connector && $actionCapability !== '' && in_array($actionCapability, $connector->capabilities(), true)) {
                $sendLock = OSH_DB::acquireLock('send_' . preg_replace('/[^a-z0-9_]/', '', (string) $job->channel_key), 20);
                if ($sendLock === '') {
                    $result = ['ok' => false, 'error' => __('ارسال این کانال مشغول است.', 'omniseller-hub'), 'retryable' => true, 'retry_after' => 30];
                } else {
                    try {
                        $result = $connector->deliver($job->action, $payload);
                    } finally {
                        OSH_DB::releaseLock($sendLock);
                    }
                }
            }
            $retry = false;
            $finalStatus = 'done';
            $productId = (int) ($payload['product_id'] ?? 0);
            if (!empty($result['ok'])) {
                $updated = $wpdb->update($table, [
                    'status' => 'done',
                    'error' => null,
                    'external_id' => (string) ($result['external_id'] ?? ''),
                    'next_attempt_at' => null,
                    'updated_at' => current_time('mysql')
                ], ['id' => $id, 'status' => 'running'], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
                if ($updated !== 1) {
                    return;
                }
            } else {
                $max = max(1, (int) apply_filters('osh_job_max_attempts', 3));
                $ambiguous = !empty($result['ambiguous'])
                    || (int) ($result['http_status'] ?? 0) >= 500
                    || (bool) preg_match('/timed out|timeout|cURL error 28|cURL error 52|cURL error 56|empty reply|connection reset/i', (string) ($result['error'] ?? ''));
                $retry = !$ambiguous && !empty($result['retryable']) && (int) $job->attempts < $max;
                $backoff = array_values((array) apply_filters('osh_job_backoff', [60, 300, 900]));
                $retryAfter = (int) ($result['retry_after'] ?? 0);
                // Connectors always include retry_after (0 when the API omitted it);
                // an absent/zero value must fall back to the configured backoff.
                $delay = $retryAfter > 0
                    ? $retryAfter
                    : (int) ($backoff[min(max(0, (int) $job->attempts - 1), count($backoff) - 1)] ?? 60);
                $delay = max(1, $delay);
                $finalStatus = $retry ? 'pending' : ($ambiguous ? 'unknown' : 'failed');
                $update = [
                    'status' => $finalStatus,
                    'error' => mb_substr((string) ($result['error'] ?? __('خطای نامشخص', 'omniseller-hub')), 0, 300),
                    'next_attempt_at' => $retry ? wp_date('Y-m-d H:i:s', time() + $delay) : null,
                    'updated_at' => current_time('mysql')
                ];
                if ($finalStatus === 'failed' && $job->action !== 'unpublish_product') {
                    $update['active_dedupe_key'] = null;
                }
                $updated = $wpdb->update($table, $update, ['id' => $id, 'status' => 'running'], null, ['%d', '%s']);
                if ($updated !== 1) {
                    return;
                }
                if ($retry) {
                    self::scheduleJob($id, $delay);
                }
            }
            $stateProduct = $productId ? wc_get_product($productId) : null;
            $stateCapability = match ($job->action) {
                'publish_product' => 'push_product',
                'sync_product', 'unpublish_product' => $job->action,
                default => '',
            };
            $channelStateRequired = $productId > 0 && $connector && $stateCapability !== '' && in_array($stateCapability, $connector->capabilities(), true);
            $channelStateSaved = null;
            if ($channelStateRequired && !$stateProduct) {
                if ($job->action === 'unpublish_product') {
                    $remoteId = (string) ($payload['remote_id'] ?? $job->external_id);
                    if ($finalStatus === 'done' && (string) ($result['state'] ?? '') === 'unpublished') {
                        $channelStateSaved = $wpdb->delete(OSH_Plugin::table('channel_product_state'), [
                            'product_id' => $productId,
                            'variation_id' => 0,
                            'channel_key' => (string) $job->channel_key,
                        ]) !== false;
                    } elseif ($finalStatus === 'pending') {
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'queued', [
                            'remote_id' => $remoteId,
                            'error' => (string) ($result['error'] ?? '')
                        ]);
                    } elseif ($finalStatus === 'unknown') {
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'unknown', [
                            'remote_id' => $remoteId,
                            'error' => (string) ($result['error'] ?? '')
                        ]);
                    } else {
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'published', [
                            'remote_id' => $remoteId,
                            'error' => (string) ($result['error'] ?? '')
                        ]);
                    }
                } else {
                    $channelStateSaved = false;
                }
            }
            if ($channelStateRequired && $stateProduct) {
                if ($finalStatus === 'done') {
                    $resultState = (string) ($result['state'] ?? 'published');
                    if ($resultState === 'unpublished') {
                        OSH_Media::forgetRemoteIdentity($productId, (string) $job->channel_key);
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'unpublished', [
                            'remote_id' => '',
                            'remote_kind' => '',
                            'fingerprint' => OSH_Channel_State::fingerprint($stateProduct, $job->channel_key),
                            'error' => null
                        ]);
                    } else {
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'published', [
                            'remote_id' => (string) ($result['external_id'] ?? ''),
                            'remote_kind' => (string) ($result['remote_kind'] ?? ''),
                            'fingerprint' => (string) ($result['fingerprint'] ?? OSH_Channel_State::fingerprint($stateProduct, $job->channel_key)),
                            'error' => null
                        ]);
                        // A product change during the request leaves drift: queue one follow-up.
                        $fresh = OSH_Channel_State::get($productId, 0, $job->channel_key);
                        if ($fresh && OSH_Channel_State::drifted($fresh)) {
                            self::enqueue($job->channel_key, 'sync_product', ['product_id' => $productId], 'sync:' . $job->channel_key . ':' . $productId, $id);
                        }
                    }
                } elseif ($finalStatus === 'pending') {
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'queued', ['error' => (string) ($result['error'] ?? '')]);
                } elseif ($finalStatus === 'unknown') {
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'unknown', ['error' => (string) ($result['error'] ?? '')]);
                } else {
                    // A failed caption edit leaves the already-published remote
                    // message in place and stale: keep it published (with the error
                    // and the old fingerprint) so drift stays visible until the
                    // manager removes/re-publishes it.
                    $previousState = OSH_Channel_State::get($productId, 0, $job->channel_key);
                    if ($job->action === 'sync_product' && $previousState && $previousState->state === 'published' && (string) $previousState->remote_id !== '') {
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'published', ['error' => (string) ($result['error'] ?? '')]);
                    } elseif ($job->action === 'unpublish_product' && !$previousState) {
                        // A failed delete may have left the remote message in place;
                        // keep its id and published ownership when no state row exists.
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'published', [
                            'remote_id' => (string) ($payload['remote_id'] ?? $job->external_id),
                            'error' => (string) ($result['error'] ?? '')
                        ]);
                    } else {
                        $channelStateSaved = OSH_Channel_State::record($productId, 0, $job->channel_key, 'failed', ['error' => (string) ($result['error'] ?? '')]);
                    }
                }
            }
            $stateFailureNeedsReconciliation = $finalStatus === 'done'
                || ($finalStatus === 'failed' && $job->action === 'unpublish_product');
            if ($channelStateSaved === false && $stateFailureNeedsReconciliation) {
                $stateError = __('وضعیت کانال یا مالکیت صف کامل نشد؛ تطبیق دستی لازم است.', 'omniseller-hub');
                $expectedStatus = $finalStatus;
                $reopened = $wpdb->update($table, [
                    'status' => 'unknown',
                    'error' => $stateError,
                    'active_dedupe_key' => (string) $job->dedupe_key !== '' ? (string) $job->dedupe_key : null,
                    'next_attempt_at' => null,
                    'updated_at' => current_time('mysql')
                ], ['id' => $id, 'status' => $expectedStatus], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
                if ($reopened === 1) {
                    $finalStatus = 'unknown';
                    $retry = false;
                    $result['ok'] = false;
                    $result['error'] = $stateError;
                    $result['ambiguous'] = true;
                } else {
                    $finalStatus = 'unknown';
                    $retry = false;
                    $result['ok'] = false;
                    $result['error'] = $stateError;
                    $result['ambiguous'] = true;
                    OSH_Plugin::audit('job_finalize_warning', 'job', $id, [
                        'channel' => (string) $job->channel_key,
                        'action' => (string) $job->action,
                        'product_id' => $productId,
                        'reason' => $stateError,
                    ]);
                }
            }
            $shouldReleaseDedupe = $channelStateSaved !== false
                && ($finalStatus === 'done' || ($finalStatus === 'failed' && $job->action === 'unpublish_product'));
            if ($shouldReleaseDedupe) {
                $dedupeReleased = $wpdb->update($table, ['active_dedupe_key' => null, 'updated_at' => current_time('mysql')], ['id' => $id, 'status' => $finalStatus], ['%s', '%s'], ['%d', '%s']);
                if ($dedupeReleased === false) {
                    $stateError = __('وضعیت کانال یا مالکیت صف کامل نشد؛ تطبیق دستی لازم است.', 'omniseller-hub');
                    $expectedStatus = $finalStatus;
                    $reopened = $wpdb->update($table, [
                        'status' => 'unknown',
                        'error' => $stateError,
                        'active_dedupe_key' => (string) $job->dedupe_key !== '' ? (string) $job->dedupe_key : null,
                        'next_attempt_at' => null,
                        'updated_at' => current_time('mysql')
                    ], ['id' => $id, 'status' => $expectedStatus], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
                    if ($reopened === 1) {
                        $finalStatus = 'unknown';
                        $retry = false;
                        $result['ok'] = false;
                        $result['error'] = $stateError;
                        $result['ambiguous'] = true;
                    } else {
                        OSH_Plugin::audit('job_finalize_warning', 'job', $id, [
                            'channel' => (string) $job->channel_key,
                            'action' => (string) $job->action,
                            'product_id' => $productId,
                            'reason' => $stateError,
                        ]);
                    }
                }
            }
            if (in_array((string) $job->action, ['announce_campaign', 'announce_campaign_edit'], true)) {
                OSH_Campaign_Announcements::jobFinalized($job, $result, $finalStatus);
            }
            self::auditChannelOutcome($id, (string) $job->channel_key, (string) $job->action, $payload, $result, $finalStatus, $retry, (int) $job->attempts, $productId);
            OSH_Plugin::audit('job_processed', 'job', $id, ['channel' => $job->channel_key, 'action' => $job->action, 'product_id' => $productId, 'variation_id' => (int) ($payload['variation_id'] ?? 0), 'ok' => !empty($result['ok']), 'retry' => $retry, 'status' => $finalStatus, 'external_id' => $result['external_id'] ?? '']);
        } finally {
            OSH_DB::releaseLock($jobLock);
        }
    }

    /**
     * Records one outcome event for a finalized channel job (not for retry waits).
     * Only identifiers and already-redacted errors are stored; audit() scrubs secrets too.
     */
    public static function auditChannelOutcome(int $jobId, string $channel, string $action, array $payload, array $result, string $finalStatus, bool $retry, int $attempts, int $productId): void
    {
        if ($retry || $finalStatus === 'pending' || $productId < 1) {
            return;
        }
        $variationId = (int) ($payload['variation_id'] ?? 0);
        $details = [
            'channel' => $channel,
            'job' => $jobId,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'action' => $action,
            'status' => $finalStatus,
            'attempt' => $attempts,
        ];
        if ($finalStatus === 'done') {
            if ($action === 'publish_product') {
                $event = 'channel_published';
                $details['remote_id'] = (string) ($result['external_id'] ?? '');
                $details['remote_kind'] = (string) ($result['remote_kind'] ?? '');
                $details['template_id'] = (int) ($payload['template_id'] ?? 0);
                if (!empty($result['media_fallback'])) {
                    $details['media_fallback'] = true;
                }
            } elseif ($action === 'unpublish_product') {
                $event = 'channel_message_deleted';
            } else {
                $event = 'channel_synced';
                if (!empty($result['external_id'])) {
                    $details['remote_id'] = (string) $result['external_id'];
                }
            }
        } else {
            if ($action === 'publish_product') {
                $event = 'channel_publish_failed';
            } elseif ($action === 'unpublish_product') {
                $event = 'channel_message_delete_failed';
            } else {
                $event = 'channel_sync_failed';
            }
            $details['error'] = mb_substr((string) ($result['error'] ?? ''), 0, 200);
        }
        OSH_Plugin::audit($event, 'product', $productId, $details);
    }

    /** Manual dead-letter retry after an operator has checked the channel. */
    public static function retryJob(int $id): array
    {
        global $wpdb;
        $table = OSH_Plugin::table('jobs');
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if ($job && (string) $job->dedupe_key !== '') {
            // A newer attempt already owns this dedupe key: retrying an old
            // failed row would bypass that attempt and could duplicate a send.
            $newer = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE dedupe_key = %s AND id > %d AND status <> 'cancelled' ORDER BY id ASC LIMIT 1",
                (string) $job->dedupe_key,
                $id
            ));
            if ($newer > 0) {
                return ['ok' => false, 'error' => __('این ارسال با یک تلاش جدیدتر جایگزین شده است؛ تلاش مجدد مجاز نیست.', 'omniseller-hub')];
            }
        }
        if ($job && in_array((string) $job->action, ['announce_campaign', 'announce_campaign_edit'], true)) {
            $payload = json_decode((string) $job->payload, true) ?: [];
            $part = (int) ($payload['announcement_id'] ?? 0) > 0 && (int) ($payload['part_no'] ?? 0) > 0
                ? OSH_Campaign_Announcements::part((int) $payload['announcement_id'], (string) $job->channel_key, (int) $payload['part_no'])
                : null;
            if (!$part || (string) $part->status !== 'failed' || (string) $part->remote_id !== '') {
                return ['ok' => false, 'error' => __('این بخش اطلاعیه در حال حاضر قابل تلاش مجدد از صف نیست؛ از صفحه اطلاعیه کمپین اقدام کنید.', 'omniseller-hub')];
            }
        }
        if ($job && (string) $job->action === 'publish_product') {
            $payload = json_decode((string) $job->payload, true) ?: [];
            $productId = (int) ($payload['product_id'] ?? 0);
            if ($productId > 0) {
                $gate = OSH_Admin_Channels::publishGate((string) $job->channel_key, $productId);
                if (empty($gate['ok'])) {
                    return ['ok' => false, 'error' => (string) ($gate['reason'] ?? __('انتشار مجدد این محصول در این کانال مجاز نیست.', 'omniseller-hub'))];
                }
            }
        }
        $suppress = $wpdb->suppress_errors(true);
        $count = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_at = NULL, error = NULL, active_dedupe_key = CASE WHEN dedupe_key = '' THEN NULL ELSE dedupe_key END, updated_at = %s WHERE id = %d AND status = 'failed'", current_time('mysql'), $id));
        $error = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppress);
        if (!$count) {
            if ($error !== '') {
                return ['ok' => false, 'error' => __('برای این آیتم کار فعال دیگری در صف است.', 'omniseller-hub')];
            }
            return ['ok' => false, 'error' => __('ارسال ناموفقی با این شناسه پیدا نشد.', 'omniseller-hub')];
        }
        self::scheduleJob($id, 1);
        return ['ok' => true, 'job' => $id];
    }

    public static function retryJobHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_retry_job');
        $id = OSH_Plugin::postInt('job_id', 0);
        $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare('SELECT channel_key, action, payload FROM ' . OSH_Plugin::table('jobs') . ' WHERE id = %d', $id));
        $payload = $row ? (json_decode((string) $row->payload, true) ?: []) : [];
        $result = self::retryJob($id);
        OSH_Plugin::audit('job_retried', 'job', $id, $result + ['channel' => $row ? (string) $row->channel_key : '', 'action' => $row ? (string) $row->action : '', 'product_id' => (int) ($payload['product_id'] ?? 0), 'variation_id' => (int) ($payload['variation_id'] ?? 0)]);
        $returnTo = OSH_Plugin::postKey('return_to', 'osh-reports') === 'osh-sync' ? 'osh-sync' : 'osh-reports';
        OSH_Plugin::redirect($returnTo, empty($result['ok']) ? $result['error'] : __('ارسال برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub'), empty($result['ok']) ? 'error' : 'success');
    }

    /**
     * Resolves an ambiguous send from an operator's real channel check.
     * Unknown is never treated as failed or succeeded automatically.
     *
     * @return array{ok: bool, status?: string, error?: string}
     */
    public static function reconcileJob(int $id, string $outcome, string $remoteId = '', string $note = ''): array
    {
        $jobLock = OSH_DB::acquireLock('job_' . $id, 0);
        if ($jobLock === '') {
            return ['ok' => false, 'error' => __('عملیات در حال اجراست؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub')];
        }
        try {
            return self::reconcileJobLocked($id, $outcome, $remoteId, $note);
        } finally {
            OSH_DB::releaseLock($jobLock);
        }
    }

    /** @return array{ok: bool, status?: string, error?: string} */
    private static function reconcileJobLocked(int $id, string $outcome, string $remoteId, string $note): array
    {
        global $wpdb;
        $table = OSH_Plugin::table('jobs');
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        $staleCompletedLease = $job
            && $job->status === 'done'
            && (string) $job->dedupe_key !== ''
            && (string) $job->active_dedupe_key === (string) $job->dedupe_key;
        if (!$job || ($job->status !== 'unknown' && !$staleCompletedLease)) {
            return ['ok' => false, 'error' => __('فقط ارسال نامشخص یا کار کامل‌شده با کلید فعال قابل تطبیق است.', 'omniseller-hub')];
        }
        $sourceStatus = (string) $job->status;
        $sent = $outcome === 'sent';
        $payload = json_decode((string) $job->payload, true) ?: [];
        $productId = (int) ($payload['product_id'] ?? 0);
        if ($sent && trim($remoteId) === '') {
            $actionName = (string) $job->action;
            $existingRemote = '';
            if (in_array($actionName, ['announce_campaign', 'announce_campaign_edit'], true)) {
                $part = OSH_Campaign_Announcements::part((int) ($payload['announcement_id'] ?? 0), (string) $job->channel_key, (int) ($payload['part_no'] ?? 0));
                $existingRemote = $part ? trim((string) $part->remote_id) : '';
            } elseif ($productId > 0) {
                $existingState = OSH_Channel_State::get($productId, 0, (string) $job->channel_key);
                $existingRemote = $existingState ? trim((string) $existingState->remote_id) : '';
            }
            if ($existingRemote === '' && in_array($actionName, ['publish_product', 'sync_product', 'announce_campaign', 'announce_campaign_edit'], true)) {
                return ['ok' => false, 'error' => __('برای تأیید «ارسال شده»، شناسهٔ پیام کانال الزامی است.', 'omniseller-hub')];
            }
        }
        if ($staleCompletedLease && self::hasNewerChannelJob((int) $job->id, (string) $job->channel_key, $productId)) {
            // A newer job for this product/channel already owns the channel state.
            // Only release this finished job's stale dedupe lease so it cannot
            // overwrite the newer state and reopen a duplicate publish.
            $released = $wpdb->update($table, ['active_dedupe_key' => null, 'updated_at' => current_time('mysql')], [
                'id' => $id,
                'status' => 'done',
                'active_dedupe_key' => (string) $job->dedupe_key,
            ], ['%s', '%s'], ['%d', '%s', '%s']);
            if ($released === false) {
                return ['ok' => false, 'error' => __('ثبت تطبیق ناموفق بود.', 'omniseller-hub')];
            }
            if ($released === 0) {
                $currentKey = (string) $wpdb->get_var($wpdb->prepare("SELECT active_dedupe_key FROM {$table} WHERE id = %d AND status = 'done'", $id));
                if ($currentKey === (string) $job->dedupe_key) {
                    return ['ok' => false, 'error' => __('ثبت تطبیق ناموفق بود.', 'omniseller-hub')];
                }
            }
            OSH_Plugin::audit('job_reconciled', 'job', $id, ['outcome' => $sent ? 'sent' : 'not_sent', 'remote_id' => $remoteId, 'note' => $note, 'channel' => (string) $job->channel_key, 'action' => (string) $job->action, 'product_id' => $productId, 'variation_id' => (int) ($payload['variation_id'] ?? 0), 'status' => 'done', 'state_untouched' => true]);
            return ['ok' => true, 'status' => 'done'];
        }
        $updated = $wpdb->update($table, [
            'status' => $sent ? 'done' : 'failed',
            'error' => $sent ? null : __('تأیید دستی: ارسال نشد. ', 'omniseller-hub') . mb_substr($note, 0, 180),
            'external_id' => $sent ? substr($remoteId, 0, 190) : '',
            'next_attempt_at' => null,
            'updated_at' => current_time('mysql')
        ], ['id' => $id, 'status' => $sourceStatus], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
        if ($updated !== 1) {
            $activeKey = $staleCompletedLease && $updated === 0
                ? (string) $wpdb->get_var($wpdb->prepare("SELECT active_dedupe_key FROM {$table} WHERE id = %d AND status = 'done'", $id))
                : '';
            if (!$staleCompletedLease || $updated !== 0 || $activeKey !== (string) $job->dedupe_key) {
                return ['ok' => false, 'error' => __('ثبت تطبیق ناموفق بود.', 'omniseller-hub')];
            }
        }
        $product = $productId ? wc_get_product($productId) : null;
        $action = (string) $job->action;
        if (in_array($action, ['announce_campaign', 'announce_campaign_edit'], true)) {
            $wpdb->update($table, ['active_dedupe_key' => null, 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%s'], ['%d']);
            OSH_Campaign_Announcements::jobFinalized($job, ['external_id' => $remoteId, 'error' => $sent ? '' : mb_substr($note, 0, 200)], $sent ? 'done' : 'failed');
            OSH_Plugin::audit('job_reconciled', 'job', $id, ['outcome' => $sent ? 'sent' : 'not_sent', 'remote_id' => $remoteId, 'note' => $note, 'channel' => (string) $job->channel_key, 'action' => $action, 'status' => $sent ? 'done' : 'failed', 'announcement' => (int) ($payload['announcement_id'] ?? 0)]);
            return ['ok' => true, 'status' => $sent ? 'done' : 'failed'];
        }
        $channelStateRequired = in_array($action, ['publish_product', 'sync_product'], true)
            || ($action === 'unpublish_product' && $productId > 0);
        $channelStateSaved = null;
        if ($channelStateRequired && !$product) {
            if ($action === 'unpublish_product') {
                if ($sent) {
                    $channelStateSaved = $wpdb->delete(OSH_Plugin::table('channel_product_state'), [
                        'product_id' => $productId,
                        'variation_id' => 0,
                        'channel_key' => (string) $job->channel_key,
                    ]) !== false;
                } else {
                    $oldState = OSH_Channel_State::get($productId, 0, (string) $job->channel_key);
                    $storedRemoteId = $oldState && (string) $oldState->remote_id !== ''
                        ? (string) $oldState->remote_id
                        : ($remoteId !== '' ? $remoteId : (string) ($payload['remote_id'] ?? $job->external_id));
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, (string) $job->channel_key, 'published', [
                        'remote_id' => $storedRemoteId,
                        'error' => __('تأیید دستی: حذف پیام ارسال نشد.', 'omniseller-hub')
                    ]);
                }
            } else {
                $stateError = __('وضعیت کانال یا مالکیت صف کامل نشد؛ تطبیق دستی لازم است.', 'omniseller-hub');
                $wpdb->update($table, [
                    'status' => 'unknown',
                    'error' => $stateError,
                    'external_id' => $sent ? substr($remoteId, 0, 190) : (string) $job->external_id,
                    'next_attempt_at' => null,
                    'updated_at' => current_time('mysql')
                ], ['id' => $id, 'status' => $sent ? 'done' : 'failed'], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
                return ['ok' => false, 'error' => $stateError];
            }
        }
        if ($product) {
            $channel = (string) $job->channel_key;
            $oldState = OSH_Channel_State::get($productId, 0, $channel);
            $oldStateName = $oldState ? (string) $oldState->state : '';
            $oldRemoteId = $oldState ? trim((string) $oldState->remote_id) : '';
            $oldFingerprint = $oldState ? (string) $oldState->fingerprint : '';
            $oldKind = $oldState ? (string) $oldState->remote_kind : '';
            $freshFingerprint = OSH_Channel_State::fingerprint($product, $channel);
            if ($action === 'unpublish_product') {
                if ($sent) {
                    // The operator confirmed deletion from the channel.
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'unpublished', [
                        'remote_id' => '',
                        'remote_kind' => '',
                        'fingerprint' => $freshFingerprint,
                        'error' => null
                    ]);
                } else {
                    // Deletion did not happen; the previous message still exists. Keep
                    // its remote id and published ownership so publishing cannot duplicate it.
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'published', [
                        'remote_id' => $oldRemoteId !== '' ? $oldRemoteId : $remoteId,
                        'remote_kind' => $oldKind,
                        'fingerprint' => $oldFingerprint !== '' ? $oldFingerprint : $freshFingerprint,
                        'error' => __('تأیید دستی: حذف پیام ارسال نشد.', 'omniseller-hub')
                    ]);
                }
            } elseif ($action === 'sync_product') {
                if ($sent) {
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'published', [
                        'remote_id' => $remoteId !== '' ? $remoteId : $oldRemoteId,
                        'remote_kind' => $oldKind,
                        'fingerprint' => $freshFingerprint,
                        'error' => null
                    ]);
                } else {
                    // The old channel message remains untouched; keep its id/fingerprint
                    // so drift stays visible and a duplicate publish is blocked.
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'published', [
                        'remote_id' => $oldRemoteId !== '' ? $oldRemoteId : $remoteId,
                        'remote_kind' => $oldKind,
                        'fingerprint' => $oldFingerprint !== '' ? $oldFingerprint : $freshFingerprint,
                        'error' => __('تأیید دستی: همگام‌سازی ارسال نشد.', 'omniseller-hub')
                    ]);
                }
            } else {
                $hasPriorMessage = $oldRemoteId !== '' && $oldStateName !== 'unpublished';
                if ($sent) {
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'published', [
                        'remote_id' => $remoteId !== '' ? $remoteId : $oldRemoteId,
                        'remote_kind' => $oldKind,
                        'fingerprint' => $freshFingerprint,
                        'error' => null
                    ]);
                } elseif ($hasPriorMessage) {
                    // Never erase an existing remote message when a later job is
                    // reconciled as not sent; keep blocking publish until it is removed.
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'published', [
                        'remote_id' => $oldRemoteId,
                        'remote_kind' => $oldKind,
                        'fingerprint' => $oldFingerprint !== '' ? $oldFingerprint : $freshFingerprint,
                        'error' => __('تأیید دستی: ارسال نشد.', 'omniseller-hub')
                    ]);
                } else {
                    $channelStateSaved = OSH_Channel_State::record($productId, 0, $channel, 'failed', [
                        'remote_id' => '',
                        'fingerprint' => $freshFingerprint,
                        'error' => __('تأیید دستی: ارسال نشد.', 'omniseller-hub')
                    ]);
                }
            }
        }
        if ($channelStateSaved === false) {
            $stateError = __('وضعیت کانال یا مالکیت صف کامل نشد؛ تطبیق دستی لازم است.', 'omniseller-hub');
            $expectedStatus = $sent ? 'done' : 'failed';
            $reverted = $wpdb->update($table, [
                'status' => 'unknown',
                'error' => $stateError,
                'external_id' => $sent ? substr($remoteId, 0, 190) : (string) $job->external_id,
                'next_attempt_at' => null,
                'updated_at' => current_time('mysql')
            ], ['id' => $id, 'status' => $expectedStatus], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
            if ($reverted !== 1) {
                OSH_Plugin::audit('job_finalize_warning', 'job', $id, ['channel' => (string) $job->channel_key, 'action' => (string) $job->action, 'product_id' => $productId, 'reason' => $stateError]);
            }
            return ['ok' => false, 'error' => $stateError];
        }
        $finalStatus = $sent ? 'done' : 'failed';
        $dedupeReleased = $wpdb->update($table, ['active_dedupe_key' => null, 'updated_at' => current_time('mysql')], ['id' => $id, 'status' => $finalStatus], ['%s', '%s'], ['%d', '%s']);
        if ($dedupeReleased === false) {
            $stateError = __('وضعیت کانال یا مالکیت صف کامل نشد؛ تطبیق دستی لازم است.', 'omniseller-hub');
            $reverted = $wpdb->update($table, [
                'status' => 'unknown',
                'error' => $stateError,
                'next_attempt_at' => null,
                'updated_at' => current_time('mysql')
            ], ['id' => $id, 'status' => $finalStatus], ['%s', '%s', '%s', '%s'], ['%d', '%s']);
            if ($reverted !== 1) {
                OSH_Plugin::audit('job_finalize_warning', 'job', $id, ['channel' => (string) $job->channel_key, 'action' => (string) $job->action, 'product_id' => $productId, 'reason' => $stateError]);
            }
            return ['ok' => false, 'error' => $stateError];
        }
        OSH_Plugin::audit('job_reconciled', 'job', $id, ['outcome' => $sent ? 'sent' : 'not_sent', 'remote_id' => $remoteId, 'note' => $note, 'channel' => (string) $job->channel_key, 'action' => (string) $job->action, 'product_id' => $productId, 'variation_id' => (int) ($payload['variation_id'] ?? 0), 'status' => $finalStatus]);
        return ['ok' => true, 'status' => $sent ? 'done' : 'failed'];
    }

    /** Whether another non-cancelled job for the same product/channel was queued after this one. */
    private static function hasNewerChannelJob(int $id, string $channel, int $productId): bool
    {
        if ($productId <= 0 || $channel === '') {
            return false;
        }
        global $wpdb;
        $table = OSH_Plugin::table('jobs');
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE id > %d AND dedupe_key IN (%s, %s, %s) AND status <> 'cancelled' LIMIT 1",
            $id,
            'publish:' . $channel . ':' . $productId,
            'sync:' . $channel . ':' . $productId,
            'unpublish:' . $channel . ':' . $productId
        ));
        if ((string) $wpdb->last_error !== '') {
            return true;
        }
        return !empty($found);
    }

    public static function reconcileJobHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_reconcile_job');
        $id = OSH_Plugin::postInt('job_id', 0);
        $outcome = OSH_Plugin::postInput('outcome') === 'sent' ? 'sent' : 'not_sent';
        $remoteId = OSH_Plugin::postText('remote_id');
        $note = OSH_Plugin::postText('note');
        $result = self::reconcileJob($id, $outcome, $remoteId, $note);
        OSH_Plugin::redirect('osh-sync', empty($result['ok']) ? ($result['error'] ?? __('تطبیق ناموفق بود.', 'omniseller-hub')) : __('نتیجه ارسال تطبیق داده شد.', 'omniseller-hub'), empty($result['ok']) ? 'error' : 'success');
    }

    /** Re-arms Action Scheduler for pending jobs (e.g. after deactivate/reactivate). */
    public static function reschedulePending(int $limit = 500): int
    {
        global $wpdb;
        $table = OSH_Plugin::table('jobs');
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$table} WHERE status = 'pending' ORDER BY id ASC LIMIT %d",
            max(1, $limit)
        )));
        foreach ($ids as $id) {
            self::scheduleJob($id, 1);
        }
        return count($ids);
    }

    /** Marks crashed workers as failed for manual review; never silently resends. */
    public static function recoverJobs(): int
    {
        global $wpdb;
        if (get_transient('osh_job_recover')) {
            return 0;
        }
        set_transient('osh_job_recover', 1, 5 * MINUTE_IN_SECONDS);
        $stale = wp_date('Y-m-d H:i:s', time() - 900);
        $jobsTable = OSH_Plugin::table('jobs');
        $staleRows = [];
        $cursor = 0;
        do {
            $chunk = $wpdb->get_results($wpdb->prepare("SELECT id, channel_key, action, payload FROM {$jobsTable} WHERE status = 'running' AND (updated_at IS NULL OR updated_at < %s) AND id > %d ORDER BY id ASC LIMIT 100", $stale, $cursor)) ?: [];
            foreach ($chunk as $row) {
                $staleRows[] = $row;
                $cursor = max($cursor, (int) $row->id);
            }
        } while (count($chunk) === 100);
        $staleError = __('کارگر ارسال قطع شد؛ وضعیت ارسال نامشخص است. با بررسی کانال تطبیق دهید.', 'omniseller-hub');
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$jobsTable} SET status = 'unknown', error = %s, next_attempt_at = NULL, updated_at = %s WHERE status = 'running' AND (updated_at IS NULL OR updated_at < %s)",
            $staleError,
            current_time('mysql'),
            $stale
        ));
        if ((int) $updated > 0 && $staleRows) {
            $summary = [];
            foreach ($staleRows as $row) {
                $payload = json_decode((string) $row->payload, true) ?: [];
                if (count($summary) < 100) {
                    $summary[] = ['job' => (int) $row->id, 'channel' => (string) $row->channel_key, 'product_id' => (int) ($payload['product_id'] ?? 0)];
                }
                $action = (string) $row->action;
                if (in_array($action, ['announce_campaign', 'announce_campaign_edit'], true) && isset($payload['announcement_id'])) {
                    $jobRow = (object) ['id' => (int) $row->id, 'channel_key' => (string) $row->channel_key, 'action' => $action, 'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE)];
                    OSH_Campaign_Announcements::jobFinalized($jobRow, ['error' => __('کارگر ارسال قطع شد؛ وضعیت نامشخص است.', 'omniseller-hub')], 'unknown');
                } elseif (in_array($action, ['publish_product', 'sync_product', 'unpublish_product'], true)) {
                    $productId = (int) ($payload['product_id'] ?? 0);
                    if ($productId > 0 && wc_get_product($productId)) {
                        OSH_Channel_State::record($productId, 0, (string) $row->channel_key, 'unknown', ['error' => $staleError]);
                    }
                }
            }
            OSH_Plugin::audit('jobs_marked_unknown', 'system', 0, ['count' => (int) $updated, 'jobs' => $summary, 'total_jobs' => count($staleRows)]);
        }
        self::reschedulePending();
        return (int) $updated;
    }

    /** Cancels a queued job; an in-flight request is never claimed as stopped. */
    public static function cancelJob(int $id): bool
    {
        global $wpdb;
        $jobsTable = OSH_Plugin::table('jobs');
        $job = $wpdb->get_row($wpdb->prepare("SELECT id, channel_key, action, payload FROM {$jobsTable} WHERE id = %d", $id));
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$jobsTable} SET status = 'cancelled', active_dedupe_key = NULL, next_attempt_at = NULL, updated_at = %s WHERE id = %d AND status = 'pending'",
            current_time('mysql'),
            $id
        ));
        if ($updated === 1) {
            if (function_exists('as_unschedule_action')) {
                as_unschedule_action('osh_process_job', [$id], 'omniseller-hub');
            }
            wp_clear_scheduled_hook('osh_process_job', [$id]);
            if ($job) {
                $payload = json_decode((string) $job->payload, true) ?: [];
                if (in_array((string) $job->action, ['announce_campaign', 'announce_campaign_edit'], true)) {
                    $fullJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobsTable} WHERE id = %d", $id));
                    if ($fullJob) {
                        OSH_Campaign_Announcements::jobFinalized($fullJob, ['error' => __('ارسال در صف لغو شد.', 'omniseller-hub')], 'failed');
                    }
                }
                $productId = (int) ($payload['product_id'] ?? 0);
                if ($productId > 0 && in_array((string) $job->action, ['publish_product', 'sync_product', 'unpublish_product'], true)) {
                    $channel = (string) $job->channel_key;
                    $state = OSH_Channel_State::get($productId, 0, $channel);
                    if ($state && (string) $state->state === 'queued') {
                        $otherActive = (int) $wpdb->get_var($wpdb->prepare(
                            "SELECT COUNT(*) FROM {$jobsTable} WHERE channel_key = %s AND id <> %d AND status IN ('pending','running','unknown') AND dedupe_key IN (%s, %s, %s)",
                            $channel,
                            $id,
                            'publish:' . $channel . ':' . $productId,
                            'sync:' . $channel . ':' . $productId,
                            'unpublish:' . $channel . ':' . $productId
                        ));
                        if ($otherActive === 0) {
                            if (trim((string) $state->remote_id) !== '') {
                                $wpdb->update(OSH_Plugin::table('channel_product_state'), [
                                    'state' => 'published',
                                    'error' => __('ارسال در صف لغو شد؛ پیام قبلی در کانال باقی است.', 'omniseller-hub'),
                                    'updated_at' => current_time('mysql'),
                                ], ['id' => (int) $state->id], ['%s', '%s', '%s'], ['%d']);
                            } else {
                                OSH_Channel_State::record($productId, 0, $channel, 'failed', [
                                    'remote_id' => '',
                                    'error' => __('ارسال در صف لغو شد.', 'omniseller-hub'),
                                ]);
                            }
                        }
                    }
                }
                OSH_Plugin::audit('job_cancelled', 'job', $id, ['channel' => (string) $job->channel_key, 'action' => (string) $job->action, 'product_id' => $productId, 'variation_id' => (int) ($payload['variation_id'] ?? 0), 'status' => 'cancelled']);
            }
        }
        return $updated === 1;
    }

    /** A deleted product must not leave channel state or queued syncs behind. */
    public static function forgetProductOperations(int $postId): void
    {
        $post = get_post($postId);
        if (!$post || !in_array($post->post_type, ['product', 'product_variation'], true)) {
            return;
        }
        global $wpdb;
        $parentId = $post->post_type === 'product_variation' ? (int) $post->post_parent : $postId;
        if ($post->post_type === 'product_variation') {
            $wpdb->delete(OSH_Plugin::table('channel_product_state'), ['product_id' => $parentId, 'variation_id' => $postId]);
            self::queueChannelSync($parentId);
            return;
        }
        // Remove published posts before the product row disappears; the job
        // carries the stored remote id so it does not need the product later.
        foreach (OSH_Plugin::messagingChannelKeys() as $channelKey) {
            $state = OSH_Channel_State::get($parentId, 0, $channelKey);
            if ($state && (string) $state->remote_id !== '') {
                $jobId = self::enqueue($channelKey, 'unpublish_product', [
                    'product_id' => $parentId,
                    'remote_id' => (string) $state->remote_id,
                ], 'unpublish:' . $channelKey . ':' . $parentId);
                if ($jobId > 0) {
                    OSH_Plugin::audit('channel_unpublish_queued', 'product', $parentId, ['channel' => $channelKey, 'job' => $jobId]);
                }
            }
        }
        $wpdb->delete(OSH_Plugin::table('channel_product_state'), ['product_id' => $parentId]);
        foreach (OSH_Plugin::messagingChannelKeys() as $channelKey) {
            foreach (['sync:' . $channelKey . ':' . $parentId, 'publish:' . $channelKey . ':' . $parentId] as $dedupeKey) {
                foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM " . OSH_Plugin::table('jobs') . " WHERE dedupe_key = %s AND status = 'pending'", $dedupeKey)) as $jobId) {
                    self::cancelJob((int) $jobId);
                }
            }
        }
    }

    /**
     * A saved product that already has a published messenger post gets one
     * deduplicated sync job per messenger. Pending publishes win over syncs.
     */
    public static function queueChannelSync(int $productId): void
    {
        $product = wc_get_product($productId);
        if (!$product) {
            return;
        }
        $parentId = $product->is_type('variation') ? (int) $product->get_parent_id() : (int) $product->get_id();
        global $wpdb;
        foreach (OSH_Plugin::messagingChannelKeys() as $channelKey) {
            $state = OSH_Channel_State::get($parentId, 0, $channelKey);
            if (!$state || $state->state !== 'published') {
                continue;
            }
            $publishing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM " . OSH_Plugin::table('jobs') . " WHERE dedupe_key = %s AND status IN ('pending','running')",
                'publish:' . $channelKey . ':' . $parentId
            ));
            if ($publishing) {
                continue;
            }
            self::enqueue($channelKey, 'sync_product', ['product_id' => $parentId], 'sync:' . $channelKey . ':' . $parentId);
        }
    }

    /**
     * Campaign price changes happen outside the normal product-save hook, so
     * every affected published product needs an explicit messenger sync.
     */
    public static function queueCampaignChannelSync(int $campaignId): void
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return;
        }
        // Enqueue only: the sync worker runs outside the campaign engine lock.
        if (OSH_Tasks::findActive('campaign_sync', '"campaign_id":' . (int) $campaignId . ',') !== null) {
            return;
        }
        OSH_Tasks::enqueue('campaign_sync', ['campaign_id' => (int) $campaignId, 'phase' => 'explicit', 'queued' => 0], 0);
    }

    /** Runs one bounded chunk for a durable task type. */
    public static function runTask(string $type, array $payload, int $cursor, int $limit): array
    {
        return match ($type) {
            'channel_rules' => self::taskChannelRules($payload, $cursor, $limit),
            'undo_channel' => self::taskUndoChannel($payload, $cursor, $limit),
            'undo_price' => self::taskUndoPrice($payload, $cursor, $limit),
            'campaign_sync' => self::taskCampaignSync($payload, $cursor, $limit),
            'automation_rule' => OSH_Automation::processRuleTask($payload, $cursor, $limit),
            'notification_drain' => OSH_Automation::processNotificationTask($payload, $cursor, $limit),
            'bulk_publish' => OSH_Publication::processTask($payload, $cursor, $limit),
            default => ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'error' => __('نوع کار ناشناخته است', 'omniseller-hub')],
        };
    }

    /** Scheduled worker for generic durable tasks. */
    public static function processTaskHook($id): void
    {
        $id = is_string($id) ? $id : '';
        if ($id === '') {
            return;
        }
        $task = OSH_Tasks::get($id);
        if (!$task) {
            return;
        }
        if ((string) $task->type === 'automation_rule') {
            OSH_Automation::resumeTask($id);
            return;
        }
        OSH_Tasks::process($id);
    }

    /**
     * One keyset page of published products priced by active channel rules.
     * The cursor is the last processed product ID and is persisted by OSH_Tasks.
     */
    public static function taskChannelRules(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        if (!OSH_Plugin::wooActive()) {
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'error' => __('ووکامرس فعال نیست', 'omniseller-hub')];
        }
        $batchId = (string) ($payload['batch_id'] ?? '');
        $dryRun = !empty($payload['dry_run']);
        $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('price_rules') . ' WHERE active = 1 ORDER BY priority DESC, id DESC') ?: [];
        $channels = array_values(array_unique(array_column($rules, 'channel_key')));
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
            $cursor,
            max(1, min(200, $limit))
        )));
        $state = [
            'batch_id' => $batchId,
            'updated' => (int) ($payload['updated'] ?? 0),
            'skipped' => (int) ($payload['skipped'] ?? 0),
            'products' => (int) ($payload['products'] ?? 0),
            'rules' => count($rules),
            'truncated' => false,
        ];
        if (!$rules) {
            if (!$dryRun && empty($payload['finalized'])) {
                update_option('osh_last_channel_batch_id', $batchId, false);
                OSH_Plugin::audit('channel_rules_applied', 'channel_price', 0, ['rules' => 0, 'updated' => 0]);
                $state['finalized'] = true;
            }
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'cursor' => $cursor, 'state' => $state, 'total' => 0];
        }
        if (!$ids) {
            if (!$dryRun && empty($payload['finalized'])) {
                update_option('osh_last_channel_batch_id', $batchId, false);
                OSH_Plugin::audit('channel_rules_applied', 'channel_price', 0, ['rules' => count($rules), 'updated' => $state['updated']]);
                $state['finalized'] = true;
            }
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'cursor' => $cursor, 'state' => $state, 'total' => $state['products']];
        }
        $campaignOwned = [];
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $ownedRows = $wpdb->get_results($wpdb->prepare(
            "SELECT cp.product_id, cp.variation_id, cp.channel_key FROM " . OSH_Plugin::table('channel_prices') . " cp
             INNER JOIN " . OSH_Plugin::table('campaigns') . " c ON c.id = cp.owner_id
             WHERE cp.owner_type = 'campaign'
               AND c.status NOT IN ('COMPLETED','CANCELLED','ended','cancelled')
               AND cp.product_id IN ({$placeholders})",
            ...$ids
        )) ?: [];
        foreach ($ownedRows as $ownedRow) {
            $campaignOwned[(int) $ownedRow->product_id . ':' . (int) $ownedRow->variation_id . ':' . $ownedRow->channel_key] = true;
        }
        $rows = [];
        $updated = 0;
        $skipped = 0;
        $previewLimit = max(1, (int) apply_filters('osh_channel_preview_limit', 1000));
        foreach ($ids as $productId) {
            $product = wc_get_product($productId);
            if (!$product) {
                continue;
            }
            $targets = [];
            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $variationId) {
                    $variation = wc_get_product($variationId);
                    if ($variation) {
                        $targets[] = [$variation, (int) $variationId, $product->get_name() . ' / ' . $variation->get_name()];
                    }
                }
            } else {
                $targets[] = [$product, 0, $product->get_name()];
            }
            $categoryIds = wp_get_post_terms($productId, 'product_cat', ['fields' => 'ids']);
            foreach ($targets as [$item, $variationId, $label]) {
                $base = (float) $item->get_regular_price();
                if ($base <= 0) {
                    continue;
                }
                foreach ($channels as $channel) {
                    $winner = OSH_Admin_Products::winningRule($rules, $channel, $productId, $categoryIds);
                    if (!$winner) {
                        continue;
                    }
                    $price = OSH_Pricing::compute($base, $winner->mode, (float) $winner->amount, (int) $winner->round_to);
                    if ($price <= 0) {
                        continue;
                    }
                    $reason = sprintf(
                        __('قانون #%d (%s، اولویت %d)', 'omniseller-hub'),
                        $winner->id,
                        (int) $winner->product_id ? __('محصول', 'omniseller-hub') : ((int) $winner->category_id ? __('دسته‌بندی', 'omniseller-hub') : __('عمومی', 'omniseller-hub')),
                        $winner->priority
                    );
                    $owned = isset($campaignOwned[$productId . ':' . $variationId . ':' . $channel]);
                    if ($dryRun) {
                        if (count($rows) < $previewLimit) {
                            $rows[] = ['label' => $label, 'channel' => $channel, 'base' => $base, 'price' => $price, 'rule' => (int) $winner->id, 'reason' => $reason, 'skip' => $owned ? __('کمپین فعال مالک قیمت این کانال است', 'omniseller-hub') : ''];
                        } elseif (!$state['truncated']) {
                            $state['truncated'] = true;
                        }
                    }
                    if ($owned) {
                        $skipped++;
                        continue;
                    }
                    if (!$dryRun) {
                        // Re-read immediately before writing: a campaign may have
                        // claimed this row while this page was being processed.
                        $existingRow = OSH_Admin_Products::channelPriceRow($productId, $channel, $variationId);
                        if ($existingRow && (string) $existingRow->owner_type === 'campaign') {
                            $ownerStatus = (int) $existingRow->owner_id > 0
                                ? $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', (int) $existingRow->owner_id))
                                : null;
                            $ownerActive = $ownerStatus !== null
                                && !in_array(OSH_Campaigns::normalizeStatus((string) $ownerStatus), ['COMPLETED', 'CANCELLED'], true);
                            if ($ownerActive) {
                                $skipped++;
                                continue;
                            }
                        }
                        $existingPrice = $existingRow === null ? null : (float) $existingRow->price;
                        if ($existingPrice !== null && abs($existingPrice - $price) < 0.009) {
                            if (!$existingRow || $existingRow->owner_type !== 'rule' || (int) $existingRow->owner_id !== (int) $winner->id) {
                                $wpdb->update(
                                    OSH_Plugin::table('channel_prices'),
                                    ['owner_type' => 'rule', 'owner_id' => (int) $winner->id, 'rule_id' => (int) $winner->id, 'updated_at' => current_time('mysql')],
                                    ['product_id' => $productId, 'variation_id' => $variationId, 'channel_key' => $channel]
                                );
                            }
                            continue;
                        }
                        $wpdb->replace(OSH_Plugin::table('channel_prices'), [
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'channel_key' => $channel,
                            'price' => $price,
                            'rule_id' => (int) $winner->id,
                            'owner_type' => 'rule',
                            'owner_id' => (int) $winner->id,
                            'updated_at' => current_time('mysql')
                        ]);
                        $wpdb->insert(OSH_Plugin::table('price_history'), [
                            'batch_id' => $batchId,
                            'created_at' => current_time('mysql'),
                            'user_id' => get_current_user_id(),
                            'channel_key' => $channel,
                            'rule_id' => (int) $winner->id,
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'old_price' => $existingPrice ?? 0,
                            'new_price' => $price,
                            'status' => 'applied'
                        ], ['%s', '%s', '%d', '%s', '%d', '%d', '%d', '%f', '%f', '%s']);
                        $updated++;
                    }
                }
            }
        }
        $state['updated'] += $updated;
        $state['skipped'] += $skipped;
        $state['products'] += count($ids);
        $done = count($ids) < max(1, min(200, $limit));
        if (!empty($payload['max_products']) && $state['products'] >= (int) $payload['max_products']) {
            $done = true;
        }
        if ($done && !$dryRun && empty($payload['finalized'])) {
            update_option('osh_last_channel_batch_id', $batchId, false);
            OSH_Plugin::audit('channel_rules_applied', 'channel_price', 0, ['rules' => count($rules), 'updated' => $state['updated']]);
            $state['finalized'] = true;
        }
        return [
            'done' => $done,
            'cursor' => (int) end($ids),
            'processed' => count($ids),
            'success' => $updated,
            'failed' => $skipped,
            'state' => $state,
            'delta' => ['updated' => $updated, 'skipped' => $skipped, 'products' => count($ids), 'rules' => count($rules), 'rows' => $rows],
            'total' => $state['products'],
        ];
    }

    /** One descending keyset page of a channel-price batch undo. */
    public static function taskUndoChannel(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $batchId = (string) ($payload['batch_id'] ?? '');
        $history = OSH_Plugin::table('price_history');
        $prices = OSH_Plugin::table('channel_prices');
        $limit = max(1, min(200, $limit));
        $total = isset($payload['total']) ? (int) $payload['total'] : null;
        if ($total === null) {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND status = 'applied'", $batchId));
        }
        $sql = "SELECT * FROM {$history} WHERE batch_id = %s AND status = 'applied'";
        $args = [$batchId];
        if ($cursor > 0) {
            $sql .= ' AND id < %d';
            $args[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT %d';
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        $restored = 0;
        $skipped = 0;
        $lastId = $cursor;
        $priceMap = [];
        if ($rows) {
            $productIds = array_values(array_unique(array_map(static fn ($row) => (int) $row->product_id, $rows)));
            $channels = array_values(array_unique(array_map(static fn ($row) => (string) $row->channel_key, $rows)));
            $productPlaceholders = implode(',', array_fill(0, count($productIds), '%d'));
            $channelPlaceholders = implode(',', array_fill(0, count($channels), '%s'));
            $currentRows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$prices} WHERE product_id IN ({$productPlaceholders}) AND channel_key IN ({$channelPlaceholders})",
                ...array_merge($productIds, $channels)
            )) ?: [];
            foreach ($currentRows as $currentRow) {
                $priceMap[(int) $currentRow->product_id . ':' . (int) $currentRow->variation_id . ':' . $currentRow->channel_key] = $currentRow;
            }
        }
        $skippedIds = [];
        $restoredIds = [];
        foreach ($rows as $row) {
            $lastId = (int) $row->id;
            $currentRow = $priceMap[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . $row->channel_key] ?? null;
            $current = $currentRow === null ? null : (float) $currentRow->price;
            if ($current === null || abs($current - (float) $row->new_price) > 0.009 || ($currentRow && $currentRow->owner_type === 'campaign')) {
                $skipped++;
                $skippedIds[] = (int) $row->id;
                continue;
            }
            if ((float) $row->old_price > 0) {
                $wpdb->replace($prices, [
                    'product_id' => (int) $row->product_id,
                    'variation_id' => (int) $row->variation_id,
                    'channel_key' => $row->channel_key,
                    'price' => (float) $row->old_price,
                    'rule_id' => 0,
                    'owner_type' => 'manual',
                    'owner_id' => 0,
                    'updated_at' => current_time('mysql')
                ]);
                $priceMap[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . $row->channel_key] = (object) ['price' => (float) $row->old_price, 'owner_type' => 'manual'];
            } else {
                $wpdb->delete($prices, ['product_id' => (int) $row->product_id, 'variation_id' => (int) $row->variation_id, 'channel_key' => $row->channel_key]);
                unset($priceMap[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . $row->channel_key]);
            }
            $restored++;
            $restoredIds[] = (int) $row->id;
        }
        foreach (['skipped' => $skippedIds, 'undone' => $restoredIds] as $newStatus => $ids) {
            if (!$ids) {
                continue;
            }
            $idPlaceholders = implode(',', array_fill(0, count($ids), '%d'));
            $wpdb->query($wpdb->prepare("UPDATE {$history} SET status = %s WHERE id IN ({$idPlaceholders})", $newStatus, ...$ids));
        }
        $done = count($rows) < $limit;
        $state = [
            'batch_id' => $batchId,
            'total' => $total,
            'restored' => (int) ($payload['restored'] ?? 0) + $restored,
            'skipped' => (int) ($payload['skipped'] ?? 0) + $skipped,
        ];
        return [
            'done' => $done,
            'cursor' => $lastId,
            'processed' => count($rows),
            'success' => $restored,
            'failed' => $skipped,
            'state' => $state,
            'delta' => ['restored' => $restored, 'skipped' => $skipped, 'total' => $total],
            'total' => $total,
        ];
    }

    /** One descending keyset page of a WooCommerce regular-price batch undo. */
    public static function taskUndoPrice(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $batchId = (string) ($payload['batch_id'] ?? '');
        $history = OSH_Plugin::table('price_history');
        $limit = max(1, min(200, $limit));
        $total = isset($payload['total']) ? (int) $payload['total'] : null;
        if ($total === null) {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND status = 'applied'", $batchId));
        }
        $sql = "SELECT * FROM {$history} WHERE batch_id = %s AND status = 'applied'";
        $args = [$batchId];
        if ($cursor > 0) {
            $sql .= ' AND id < %d';
            $args[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT %d';
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        $restored = 0;
        $skipped = 0;
        $lastId = $cursor;
        foreach ($rows as $row) {
            $lastId = (int) $row->id;
            $item = (int) $row->variation_id ? wc_get_product((int) $row->variation_id) : wc_get_product((int) $row->product_id);
            if (!$item) {
                $wpdb->update($history, ['status' => 'missing'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $skipped++;
                continue;
            }
            $current = (float) $item->get_regular_price();
            if (abs($current - (float) $row->new_price) > 0.009) {
                $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $skipped++;
                continue;
            }
            $item->set_regular_price((string) $row->old_price);
            $item->save();
            $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $row->id], ['%s'], ['%d']);
            $restored++;
        }
        $done = count($rows) < $limit;
        $state = [
            'batch_id' => $batchId,
            'total' => $total,
            'restored' => (int) ($payload['restored'] ?? 0) + $restored,
            'skipped' => (int) ($payload['skipped'] ?? 0) + $skipped,
        ];
        return [
            'done' => $done,
            'cursor' => $lastId,
            'processed' => count($rows),
            'success' => $restored,
            'failed' => $skipped,
            'state' => $state,
            'delta' => ['restored' => $restored, 'skipped' => $skipped, 'total' => $total],
            'total' => $total,
        ];
    }

    /**
     * Queues channel sync jobs for one campaign in keyset pages. Explicit
     * campaign selections are processed first, then category products.
     */
    public static function taskCampaignSync(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $campaignId = (int) ($payload['campaign_id'] ?? 0);
        $phase = (string) ($payload['phase'] ?? 'explicit');
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'state' => ['phase' => 'done']];
        }
        $limit = max(1, min(200, $limit));
        $queued = 0;
        if ($phase === 'explicit') {
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                'SELECT DISTINCT product_id FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d AND product_id > %d ORDER BY product_id ASC LIMIT %d',
                $campaignId,
                $cursor,
                $limit
            )));
            foreach ($ids as $productId) {
                self::queueChannelSync($productId);
                $queued++;
            }
            $done = count($ids) < $limit;
            if ($done) {
                if (OSH_Campaigns::categoryIds($campaign)) {
                    return ['done' => false, 'cursor' => 0, 'processed' => count($ids), 'success' => $queued, 'failed' => 0, 'state' => ['phase' => 'category', 'queued' => (int) ($payload['queued'] ?? 0) + $queued], 'delta' => ['queued' => $queued]];
                }
                return ['done' => true, 'cursor' => 0, 'processed' => count($ids), 'success' => $queued, 'failed' => 0, 'state' => ['phase' => 'done', 'queued' => (int) ($payload['queued'] ?? 0) + $queued], 'delta' => ['queued' => $queued]];
            }
            return ['done' => false, 'cursor' => (int) end($ids), 'processed' => count($ids), 'success' => $queued, 'failed' => 0, 'state' => ['phase' => 'explicit', 'queued' => (int) ($payload['queued'] ?? 0) + $queued], 'delta' => ['queued' => $queued]];
        }
        $categoryIds = OSH_Campaigns::categoryIds($campaign);
        $categoryPlaceholders = implode(',', array_fill(0, max(1, count($categoryIds)), '%d'));
        $ids = $categoryIds ? array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE p.post_type = 'product' AND p.post_status = 'publish'
               AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$categoryPlaceholders}) AND p.ID > %d
             ORDER BY p.ID ASC LIMIT %d",
            ...array_merge($categoryIds, [$cursor, $limit])
        ))) : [];
        foreach ($ids as $productId) {
            self::queueChannelSync($productId);
            $queued++;
        }
        $done = count($ids) < $limit;
        return [
            'done' => $done,
            'cursor' => $done ? 0 : (int) end($ids),
            'processed' => count($ids),
            'success' => $queued,
            'failed' => 0,
            'state' => ['phase' => $done ? 'done' : 'category', 'queued' => (int) ($payload['queued'] ?? 0) + $queued],
            'delta' => ['queued' => $queued],
        ];
    }
}
