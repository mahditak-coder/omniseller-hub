<?php
/**
 * Unified, read-only operation view over the two existing queues.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Operations
{
    /** @return array<string, string> Translated operation status labels. */
    public static function statuses(): array
    {
        return [
            'queued' => __('در صف', 'omniseller-hub'),
            'running' => __('در حال اجرا', 'omniseller-hub'),
            'succeeded' => __('موفق', 'omniseller-hub'),
            'partial' => __('بخشی موفق', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'unknown' => __('نامشخص', 'omniseller-hub'),
            'cancelled' => __('لغوشده', 'omniseller-hub'),
            'paused' => __('متوقف', 'omniseller-hub'),
        ];
    }

    public static function normalizeJob(string $status): string
    {
        return match ($status) {
            'pending' => 'queued',
            'running' => 'running',
            'done' => 'succeeded',
            'failed' => 'failed',
            'unknown' => 'unknown',
            'cancelled' => 'cancelled',
            default => 'queued',
        };
    }

    public static function normalizeBatch(object $batch): string
    {
        return match ($batch->status) {
            'pending' => 'queued',
            'running' => 'running',
            'paused' => 'paused',
            'cancelled' => 'cancelled',
            'done' => match (true) {
                (int) $batch->failed > 0 && (int) $batch->success > 0 => 'partial',
                (int) $batch->failed > 0 => 'failed',
                default => 'succeeded',
            },
            default => 'queued',
        };
    }

    /**
     * @return array{rows: array<int, object>, total: int, pages: int}
     */
    public static function list(array $filters = [], int $perPage = 20, int $page = 1): array
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $batches = OSH_Plugin::table('batches');
        $jobWhere = ['1 = 1'];
        $batchWhere = ['1 = 1'];
        $jobParams = [];
        $batchParams = [];

        $kind = (string) ($filters['kind'] ?? '');
        if ($kind === 'job') {
            $batchWhere[] = '1 = 0';
        } elseif ($kind === 'batch') {
            $jobWhere[] = '1 = 0';
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '') {
            $jobStatuses = match ($status) {
                'queued' => ['pending'],
                'running' => ['running'],
                'succeeded' => ['done'],
                'failed' => ['failed'],
                'unknown' => ['unknown'],
                'cancelled' => ['cancelled'],
                default => [],
            };
            if ($status === 'unknown') {
                $jobWhere[] = "(status = 'unknown' OR (status = 'done' AND dedupe_key <> '' AND active_dedupe_key = dedupe_key))";
            } elseif ($status === 'succeeded') {
                $jobWhere[] = "status = 'done' AND NOT (dedupe_key <> '' AND active_dedupe_key = dedupe_key)";
            } elseif ($jobStatuses) {
                $jobWhere[] = 'status IN (' . implode(',', array_fill(0, count($jobStatuses), '%s')) . ')';
                $jobParams = array_merge($jobParams, $jobStatuses);
            } else {
                $jobWhere[] = '1 = 0';
            }
            $batchStatus = match ($status) {
                'queued' => "status = 'pending'",
                'running' => "status = 'running'",
                'paused' => "status = 'paused'",
                'cancelled' => "status = 'cancelled'",
                'succeeded' => "status = 'done' AND failed = 0",
                'partial' => "status = 'done' AND failed > 0 AND success > 0",
                'failed' => "status = 'done' AND failed > 0 AND success = 0",
                default => '1 = 0',
            };
            $batchWhere[] = $batchStatus;
        }

        $actor = (int) ($filters['actor'] ?? 0);
        if ($actor > 0) {
            $jobWhere[] = 'actor_id = %d';
            $jobParams[] = $actor;
            $batchWhere[] = 'actor_id = %d';
            $batchParams[] = $actor;
        }
        $correlation = trim((string) ($filters['correlation'] ?? ''));
        if ($correlation !== '') {
            $like = '%' . $wpdb->esc_like($correlation) . '%';
            $jobWhere[] = 'correlation_id LIKE %s';
            $jobParams[] = $like;
            $batchWhere[] = 'correlation_id LIKE %s';
            $batchParams[] = $like;
        }

        $union = "SELECT 'job' kind, id ref, channel_key channel, action title, CASE WHEN status = 'done' AND dedupe_key <> '' AND active_dedupe_key = dedupe_key THEN 'unknown' ELSE status END raw_status, attempts, created_at, updated_at, correlation_id, actor_id, error, 0 total, 0 success, 0 failed FROM {$jobs} WHERE " . implode(' AND ', $jobWhere)
            . " UNION ALL "
            . "SELECT 'batch' kind, id ref, type channel, type title, status raw_status, 0 attempts, created_at, updated_at, correlation_id, actor_id, message error, total, success, failed FROM {$batches} WHERE " . implode(' AND ', $batchWhere);
        $args = array_merge($jobParams, $batchParams);
        $perPage = max(1, min(100, $perPage));
        $offset = (max(1, $page) - 1) * $perPage;
        $countQuery = "SELECT COUNT(*) FROM ({$union}) operations";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countQuery, ...$args)) : $wpdb->get_var($countQuery));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM ({$union}) operations ORDER BY created_at DESC LIMIT %d OFFSET %d", ...array_merge($args, [$perPage, $offset])));

        $actorIds = [];
        foreach ($rows as $row) {
            if ((int) $row->actor_id > 0) {
                $actorIds[] = (int) $row->actor_id;
            }
        }
        if ($actorIds) {
            cache_users(array_values(array_unique($actorIds)));
        }
        foreach ($rows as $row) {
            $row->status = $row->kind === 'job'
                ? self::normalizeJob((string) $row->raw_status)
                : self::normalizeBatch((object) ['status' => $row->raw_status, 'success' => $row->success, 'failed' => $row->failed]);
            $row->progress = $row->kind === 'batch'
                ? ((int) $row->total > 0 ? (int) round((($row->success + $row->failed) / $row->total) * 100) : 0)
                : (in_array($row->raw_status, ['pending', 'running'], true) ? 0 : 100);
            $user = (int) $row->actor_id ? get_userdata((int) $row->actor_id) : null;
            $row->actor = $user ? $user->display_name : '—';
        }
        return ['rows' => $rows, 'total' => $total, 'pages' => max(1, (int) ceil($total / $perPage))];
    }

    /**
     * Recent operations that touched one product (job payload or batch item).
     *
     * @return array{jobs: array<int, object>, batches: array<int, object>}
     */
    public static function forProduct(int $productId, int $limit = 10): array
    {
        global $wpdb;
        $limit = max(1, $limit);
        $jobs = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('jobs') . ' WHERE payload LIKE %s OR payload LIKE %s ORDER BY id DESC LIMIT %d',
            '%"product_id":' . $productId . '}%',
            '%"product_id":' . $productId . ',%',
            $limit
        ));
        $batches = $wpdb->get_results($wpdb->prepare(
            'SELECT DISTINCT b.* FROM ' . OSH_Plugin::table('batches') . ' b INNER JOIN ' . OSH_Plugin::table('batch_items') . ' i ON i.batch_id = b.id WHERE i.product_id = %d ORDER BY b.created_at DESC LIMIT %d',
            $productId,
            $limit
        ));
        return ['jobs' => $jobs, 'batches' => $batches];
    }

    /** Users that actually appear as an operation actor. */
    public static function actors(): array    {
        global $wpdb;
        $ids = $wpdb->get_col(
            'SELECT DISTINCT actor_id FROM (SELECT actor_id FROM ' . OSH_Plugin::table('jobs') . ' UNION ALL SELECT actor_id FROM ' . OSH_Plugin::table('batches') . ') actors WHERE actor_id > 0'
        );
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
        if ($ids) {
            cache_users($ids);
        }
        foreach ($ids as $id) {
            $user = get_userdata((int) $id);
            if ($user) {
                $out[(int) $id] = $user->display_name;
            }
        }
        return $out;
    }
}
