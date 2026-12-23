<?php
/**
 * Admin product pricing, inventory, media, catalog pickers, batch jobs and channel price rule handlers.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Admin_Products
{
    public static function pagePricing(): void
    {
        OSH_Admin_UI::shell(__('محصولات و قیمت', 'omniseller-hub'), __('قیمت‌گذاری گروهی با پیش‌نمایش و تاریخچه', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            if (OSH_Plugin::getInput('product_id') !== '' && OSH_Plugin::getInput('product_id') !== '0') {
                wp_enqueue_media();
            }
            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
            $categories = is_array($categories) ? $categories : [];
            $preview = get_transient('osh_price_preview_' . get_current_user_id());
            $preview = is_array($preview) ? $preview : null;
            $previewParams = is_array($preview['params'] ?? null) ? $preview['params'] : [];
            $previewRows = is_array($preview['rows'] ?? null) ? $preview['rows'] : [];
            $previewCategories = array_values(array_filter(array_map('intval', (array) ($previewParams['categories'] ?? []))));
            $previewProducts = array_values(array_filter(array_map('intval', (array) ($previewParams['products'] ?? []))));
            $formMode = in_array($previewParams['mode'] ?? '', ['percent', 'fixed', 'set'], true) ? (string) $previewParams['mode'] : 'percent';
            $formDirection = in_array($previewParams['direction'] ?? '', ['increase', 'decrease'], true) ? (string) $previewParams['direction'] : 'increase';
            $formAmount = isset($previewParams['amount']) ? abs((float) $previewParams['amount']) : 10;
            $formRound = isset($previewParams['round']) ? max(1, (int) $previewParams['round']) : 1000;
            $modeLabels = ['percent' => __('درصدی', 'omniseller-hub'), 'fixed' => __('مبلغ ثابت', 'omniseller-hub'), 'set' => __('قیمت مستقیم', 'omniseller-hub')];
            $directionLabels = ['increase' => __('افزایش', 'omniseller-hub'), 'decrease' => __('کاهش', 'omniseller-hub')];
            $previewEligible = 0;
            foreach ($previewRows as $previewRow) {
                if (($previewRow['skip'] ?? '') === '') {
                    $previewEligible++;
                }
            }
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قیمت‌گذاری گروهی', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('دسته‌بندی‌ها را انتخاب کن یا از جدول پایین چند محصول را تیک بزن. هیچ قیمتی تا گرفتن پیش‌نمایش و تأیید نهایی موارد انتخاب‌شده تغییر نمی‌کند.', 'omniseller-hub'); ?></p>
                <form id="osh-bulk-price" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form" data-osh-price-form>
                    <?php OSH_Plugin::nonceField('osh_apply_pricing'); ?>
                    <input type="hidden" name="action" value="osh_apply_pricing">
                    <fieldset class="osh-price-step">
                        <legend><?php echo esc_html__('۱. محصولات و نوع تغییر', 'omniseller-hub'); ?></legend>
                        <div class="osh-fields">
                            <label class="osh-wide"><?php echo esc_html__('دسته‌بندی‌ها (چندتایی؛ بدون انتخاب یعنی همه محصولات)', 'omniseller-hub'); ?><select name="categories[]" multiple size="6" aria-label="<?php echo esc_attr__('دسته‌بندی‌های قیمت‌گذاری', 'omniseller-hub'); ?>"><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected(in_array((int) $cat->term_id, $previewCategories, true)); ?>><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                            <label><?php echo esc_html__('نوع تغییر', 'omniseller-hub'); ?><select name="mode"><option value="percent" <?php selected($formMode, 'percent'); ?>><?php echo esc_html__('درصدی', 'omniseller-hub'); ?></option><option value="fixed" <?php selected($formMode, 'fixed'); ?>><?php echo esc_html__('مبلغ ثابت', 'omniseller-hub'); ?></option><option value="set" <?php selected($formMode, 'set'); ?>><?php echo esc_html__('تعیین مستقیم قیمت', 'omniseller-hub'); ?></option></select></label>
                            <label><?php echo esc_html__('جهت تغییر', 'omniseller-hub'); ?><select name="direction"><option value="increase" <?php selected($formDirection, 'increase'); ?>><?php echo esc_html__('افزایش', 'omniseller-hub'); ?></option><option value="decrease" <?php selected($formDirection, 'decrease'); ?>><?php echo esc_html__('کاهش', 'omniseller-hub'); ?></option></select></label>
                            <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="amount" step="0.01" min="0" value="<?php echo esc_attr((string) $formAmount); ?>" required></label>
                            <label><?php echo esc_html__('گردکردن به', 'omniseller-hub'); ?><input type="number" name="round" step="1" min="1" value="<?php echo esc_attr((string) $formRound); ?>"></label>
                        </div>
                        <input type="hidden" name="category" value="<?php echo esc_attr((string) ($previewCategories[0] ?? 0)); ?>">
                        <input type="hidden" name="categories_provided" value="1">
                        <div class="osh-inline">
                            <button class="button button-secondary" name="phase" value="preview"><?php echo esc_html__('گرفتن پیش‌نمایش', 'omniseller-hub'); ?></button>
                            <span id="osh-selection-count" class="osh-help"></span>
                            <button type="button" class="button" data-osh-clear-selection><?php echo esc_html__('پاک کردن انتخاب محصولات', 'omniseller-hub'); ?></button>
                        </div>
                        <p class="osh-help"><?php echo esc_html__('اگر محصولی را از کاتالوگ تیک بزنی، فقط همان محصولات تغییر می‌کنند و انتخاب دسته نادیده گرفته می‌شود.', 'omniseller-hub'); ?></p>
                    </fieldset>
                </form>
            </section>
            <?php if ($preview) : ?>
                <section class="osh-panel" data-osh-price-preview>
                    <h2><?php echo esc_html__('۲. پیش‌نمایش (', 'omniseller-hub'); ?><?php echo esc_html(count($previewRows)); ?> <?php echo esc_html__('مورد)', 'omniseller-hub'); ?></h2>
                    <?php if ($previewParams) : ?>
                        <p class="osh-help"><?php echo esc_html__('این پیش‌نمایش با این تنظیمات ساخته شده:', 'omniseller-hub'); ?> <strong><?php echo esc_html(($modeLabels[$previewParams['mode']] ?? $previewParams['mode']) . ' ' . ($directionLabels[$previewParams['direction']] ?? '') . ' ' . abs((float) $previewParams['amount']) . esc_html__(' · گردکردن ', 'omniseller-hub') . $previewParams['round'] . ' · ' . OSH_Utils::jdate((string) $previewParams['at'])); ?></strong><?php echo esc_html__('. اگر مقدار فرم را تغییر دادی، دوباره پیش‌نمایش بگیر.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                    <?php if (!empty($preview['truncated'])) : ?><div class="osh-state is-warning"><span><?php echo esc_html__('تعداد محصولات بیشتر از سقف پیش‌نمایش است؛ فقط بخشی نمایش داده شد.', 'omniseller-hub'); ?></span></div><?php endif; ?>
                    <p class="osh-help" data-osh-price-stale hidden><?php echo esc_html__('تنظیمات فرم تغییر کرده است؛ این پیش‌نمایش کهنه است. ابتدا دوباره پیش‌نمایش بگیر.', 'omniseller-hub'); ?></p>
                    <form id="osh-price-apply" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php OSH_Plugin::nonceField('osh_apply_pricing'); ?>
                        <input type="hidden" name="action" value="osh_apply_pricing">
                        <input type="hidden" name="phase" value="apply">
                        <input type="hidden" name="preview_token" value="<?php echo esc_attr((string) ($preview['token'] ?? '')); ?>">
                        <input type="hidden" name="selection_provided" value="1">
                        <input type="hidden" name="mode" value="<?php echo esc_attr((string) ($previewParams['mode'] ?? 'percent')); ?>">
                        <input type="hidden" name="direction" value="<?php echo esc_attr((string) ($previewParams['direction'] ?? 'increase')); ?>">
                        <input type="hidden" name="amount" value="<?php echo esc_attr((string) ($previewParams['amount'] ?? '0')); ?>">
                        <input type="hidden" name="round" value="<?php echo esc_attr((string) ($previewParams['round'] ?? '1000')); ?>">
                        <input type="hidden" name="category" value="<?php echo esc_attr((string) ($previewParams['category'] ?? 0)); ?>">
                        <input type="hidden" name="categories_provided" value="1">
                        <?php foreach ((array) ($previewParams['categories'] ?? []) as $previewCategoryId) : ?><input type="hidden" name="categories[]" value="<?php echo esc_attr((string) $previewCategoryId); ?>"><?php endforeach; ?>
                        <?php foreach ((array) ($previewParams['products'] ?? []) as $previewProductId) : ?><input type="hidden" name="products[]" value="<?php echo esc_attr((string) $previewProductId); ?>"><?php endforeach; ?>
                    </form>
                    <div class="osh-inline">
                        <label class="osh-check"><input type="checkbox" data-osh-preview-select-all checked> <?php echo esc_html__('انتخاب همه موارد قابل اعمال', 'omniseller-hub'); ?></label>
                        <span class="osh-help" data-osh-preview-count data-osh-label="<?php echo esc_attr__('%d مورد انتخاب شده', 'omniseller-hub'); ?>"><?php echo esc_html(sprintf(__('%d مورد انتخاب شده', 'omniseller-hub'), $previewEligible)); ?></span>
                    </div>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('انتخاب', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول / تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت فعلی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت پیشنهادی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تغییر', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$previewRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('محصولی با این تنظیمات پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($previewRows as $row) : ?>
                        <?php
                        $rowKey = (string) ($row['key'] ?? ((int) ($row['id'] ?? 0) . ':' . (int) ($row['variation_id'] ?? 0)));
                        $rowSkip = (string) ($row['skip'] ?? '');
                        $rowOld = (float) ($row['old'] ?? 0);
                        $rowNew = (float) ($row['new'] ?? 0);
                        $rowDiff = $rowNew - $rowOld;
                        $rowDelta = array_key_exists('delta', $row) ? (float) $row['delta'] : OSH_Pricing::deltaPercent($rowOld, $rowNew);
                        $rowChanged = array_key_exists('changed', $row) ? (bool) $row['changed'] : abs($rowDiff) >= 0.009;
                        ?>
                        <tr<?php echo $rowSkip !== '' ? ' class="osh-row-skipped"' : ''; ?>>
                            <td><input type="checkbox" name="keys[]" value="<?php echo esc_attr($rowKey); ?>" form="osh-price-apply" data-osh-preview-key <?php checked($rowSkip === ''); ?> <?php disabled($rowSkip !== ''); ?> aria-label="<?php echo esc_attr(sprintf(__('انتخاب %s', 'omniseller-hub'), (string) ($row['name'] ?? $rowKey))); ?>"></td>
                            <td><?php echo esc_html((string) ($row['name'] ?? '')); ?><?php if (!empty($row['variation_id'])) : ?> <small class="muted">#<?php echo esc_html((int) $row['variation_id']); ?></small><?php endif; ?></td>
                            <td><?php echo wp_kses_post(wc_price($rowOld)); ?></td>
                            <td><?php echo wp_kses_post(wc_price($rowNew)); ?></td>
                            <td><?php echo esc_html(($rowDiff >= 0 ? '+' : '−') . number_format_i18n(abs($rowDiff)) . ' (' . (($rowDelta >= 0 ? '+' : '') . $rowDelta) . esc_html__('٪', 'omniseller-hub') . ')'); ?></td>
                            <td><?php if ($rowSkip !== '') : ?><span class="osh-pill warn"><?php echo esc_html($rowSkip); ?></span><?php elseif ($rowChanged) : ?><span class="osh-pill ok"><?php echo esc_html__('قابل اعمال', 'omniseller-hub'); ?></span><?php else : ?><span class="osh-pill muted"><?php echo esc_html__('بدون تغییر', 'omniseller-hub'); ?></span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                    <div class="osh-inline">
                        <button class="button button-primary" type="submit" form="osh-price-apply" data-osh-price-apply data-osh-confirm="<?php echo esc_attr__('فقط موارد انتخاب‌شده اعمال شوند؟', 'omniseller-hub'); ?>"><?php echo esc_html__('۳. اعمال موارد انتخاب‌شده', 'omniseller-hub'); ?></button>
                    </div>
                </section>
            <?php endif; ?>
            <?php if (get_option('osh_last_batch_id')) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline" data-osh-confirm="<?php echo esc_attr__('آخرین تغییر قیمت گروهی بازگردانی شود؟', 'omniseller-hub'); ?>">
                    <?php OSH_Plugin::nonceField('osh_undo_pricing'); ?>
                    <input type="hidden" name="action" value="osh_undo_pricing">
                    <button class="button"><?php echo esc_html__('↩ بازگردانی آخرین تغییر قیمت', 'omniseller-hub'); ?></button>
                </form>
            <?php endif; ?>

            <?php
            $workspaceId = OSH_Plugin::getInt('product_id', 0);
            if ($workspaceId) :
                $workspaceProduct = wc_get_product($workspaceId);
                if (!$workspaceProduct) : ?>
                    <section class="osh-panel"><div class="osh-empty"><strong><?php echo esc_html__('محصول پیدا نشد.', 'omniseller-hub'); ?></strong></div></section>
                <?php else :
                    $workspaceVariations = $workspaceProduct->is_type('variable') ? array_map('intval', $workspaceProduct->get_children()) : [];
                    $workspacePrices = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('channel_prices') . ' WHERE product_id = %d ORDER BY channel_key, variation_id', $workspaceId));
                    $workspaceStates = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('channel_product_state') . ' WHERE product_id = %d ORDER BY channel_key', $workspaceId));
                    $workspaceOps = OSH_Operations::forProduct($workspaceId, 8);
                    $workspacePrefixes = array_merge([$workspaceId . ':0'], array_map(static fn ($vid) => $workspaceId . ':' . (int) $vid, $workspaceVariations));
                    $workspaceCampaigns = [];
                    foreach ($wpdb->get_results("SELECT * FROM " . OSH_Plugin::table('campaigns') . " WHERE status IN ('ACTIVE','running')") as $runningCampaign) {
                        if (array_intersect(array_keys(OSH_Campaigns::targetKeys($runningCampaign)), $workspacePrefixes)) {
                            $workspaceCampaigns[] = $runningCampaign;
                        }
                    }
                    $workspaceStateLabels = ['draft' => __('پیش‌نویس', 'omniseller-hub'), 'queued' => __('در صف', 'omniseller-hub'), 'published' => __('منتشرشده', 'omniseller-hub'), 'unpublished' => __('برداشته‌شده', 'omniseller-hub'), 'blocked' => __('مسدود (قاعده خودکار)', 'omniseller-hub'), 'failed' => __('ناموفق', 'omniseller-hub'), 'unknown' => __('نامشخص', 'omniseller-hub')];
                    $workspaceOpsRows = [];
                    foreach ($workspaceOps['jobs'] as $jobRow) {
                        $workspaceOpsRows[] = ['kind' => __('ارسال', 'omniseller-hub'), 'ref' => 'J#' . $jobRow->id, 'status' => OSH_Operations::normalizeJob((string) $jobRow->status), 'attempts' => (int) $jobRow->attempts, 'at' => $jobRow->updated_at ?: $jobRow->created_at, 'error' => (string) $jobRow->error];
                    }
                    foreach ($workspaceOps['batches'] as $batchRow) {
                        $workspaceOpsRows[] = ['kind' => __('گروهی', 'omniseller-hub'), 'ref' => 'B#' . $batchRow->id, 'status' => OSH_Operations::normalizeBatch($batchRow), 'attempts' => 0, 'at' => $batchRow->updated_at, 'error' => (string) $batchRow->message];
                    }
                    array_multisort(array_column($workspaceOpsRows, 'at'), SORT_DESC, SORT_STRING, $workspaceOpsRows);
                    ?>
                    <section class="osh-panel">
                        <div class="osh-page-head">
                            <div><h2><?php echo esc_html__('جزئیات محصول:', 'omniseller-hub'); ?> <?php echo esc_html($workspaceProduct->get_name()); ?></h2><p class="osh-sub">#<?php echo esc_html($workspaceId); ?><?php echo $workspaceProduct->get_sku() ? ' · ' . esc_html($workspaceProduct->get_sku()) : ''; ?></p></div>
                            <div class="osh-inline"><a class="button" href="<?php echo esc_url((string) get_edit_post_link($workspaceId)); ?>"><?php echo esc_html__('ویرایش در ووکامرس', 'omniseller-hub'); ?></a><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing')); ?>"><?php echo esc_html__('بستن', 'omniseller-hub'); ?></a></div>
                        </div>
                        <div class="osh-grid two">
                            <div>
                                <h3><?php echo esc_html__('قیمت پایه و موجودی', 'omniseller-hub'); ?></h3>
                                <ul class="osh-list">
                                    <li><?php echo esc_html__('قیمت عادی:', 'omniseller-hub'); ?> <strong><?php echo wp_kses_post(wc_price((float) $workspaceProduct->get_regular_price())); ?></strong></li>
                                    <li><?php echo esc_html__('قیمت حراج:', 'omniseller-hub'); ?> <strong><?php echo $workspaceProduct->get_sale_price() !== '' ? wp_kses_post(wc_price((float) $workspaceProduct->get_sale_price())) : '—'; ?></strong></li>
                                    <li><?php echo esc_html__('موجودی:', 'omniseller-hub'); ?> <strong><?php echo esc_html($workspaceProduct->managing_stock() ? ($workspaceProduct->get_stock_quantity() ?? '—') : OSH_Plugin::stockStatusLabel((string) $workspaceProduct->get_stock_status())); ?></strong></li>
                                    <li><?php echo esc_html__('وضعیت:', 'omniseller-hub'); ?> <strong><?php echo esc_html(OSH_Plugin::productStatusLabel((string) $workspaceProduct->get_status())); ?></strong></li>
                                </ul>
                                <h3><?php echo esc_html__('کمپین فعال', 'omniseller-hub'); ?></h3>
                                <div class="osh-inline"><?php if (!$workspaceCampaigns) : ?><span class="muted"><?php echo esc_html__('کمپین فعالی این محصول را پوشش نمی‌دهد.', 'omniseller-hub'); ?></span><?php endif; ?><?php foreach ($workspaceCampaigns as $workspaceCampaign) : ?><span class="osh-pill ok"><?php echo esc_html($workspaceCampaign->name); ?></span><?php endforeach; ?></div>
                            </div>
                            <div>
                                <h3><?php echo esc_html__('وضعیت انتشار کانال', 'omniseller-hub'); ?></h3>
                                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین تأیید', 'omniseller-hub'); ?></th></tr></thead><tbody>
                                <?php if (!$workspaceStates) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز در کانالی منتشر نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                                <?php foreach ($workspaceStates as $workspaceState) : ?><tr><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $workspaceState->channel_key)); ?></td><td><span class="osh-pill <?php echo $workspaceState->state === 'published' ? 'ok' : ($workspaceState->state === 'failed' ? 'danger' : 'muted'); ?>"><?php echo esc_html($workspaceStateLabels[$workspaceState->state] ?? $workspaceState->state); ?></span></td><td><?php echo esc_html($workspaceState->remote_id ?: '—'); ?></td><td><?php echo esc_html($workspaceState->last_confirmed_at ? OSH_Utils::jdate($workspaceState->last_confirmed_at) : '—'); ?></td></tr><?php endforeach; ?>
                                </tbody></table>
                            </div>
                        </div>
                        <?php self::productMediaPanel($workspaceProduct); ?>
                        <h3><?php echo esc_html__('قیمت کانال‌ها', 'omniseller-hub'); ?></h3>
                        <?php $workspaceOwnerLabels = ['campaign' => __('کمپین', 'omniseller-hub'), 'rule' => __('قاعده', 'omniseller-hub'), 'manual' => __('دستی', 'omniseller-hub')]; ?>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مالکیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین به‌روزرسانی', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php if (!$workspacePrices) : ?><tr class="osh-empty-row"><td colspan="5"><div class="osh-empty is-compact"><?php echo esc_html__('قیمت کانالی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                        <?php foreach ($workspacePrices as $workspacePrice) : $workspaceOwnerRef = in_array($workspacePrice->owner_type, ['campaign', 'rule'], true) ? (int) ($workspacePrice->owner_id ?: $workspacePrice->rule_id) : 0; ?><tr><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $workspacePrice->channel_key)); ?></td><td><?php echo esc_html($workspacePrice->variation_id ?: '—'); ?></td><td><?php echo wp_kses_post(wc_price((float) $workspacePrice->price)); ?></td><td><?php echo esc_html(($workspaceOwnerLabels[$workspacePrice->owner_type] ?? ($workspacePrice->owner_type ?: esc_html__('نامشخص', 'omniseller-hub'))) . ($workspaceOwnerRef ? ' #' . $workspaceOwnerRef : '')); ?></td><td><?php echo esc_html(OSH_Utils::jdate($workspacePrice->updated_at)); ?></td></tr><?php endforeach; ?>
                        </tbody></table>
                        <h3><?php echo esc_html__('عملیات این محصول', 'omniseller-hub'); ?></h3>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php if (!$workspaceOpsRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('عملیاتی برای این محصول ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                        <?php foreach ($workspaceOpsRows as $workspaceOp) : ?><tr><td><?php echo esc_html($workspaceOp['kind']); ?></td><td><?php echo esc_html($workspaceOp['ref']); ?></td><td><?php $opLabels = OSH_Operations::statuses(); echo esc_html($opLabels[$workspaceOp['status']] ?? $workspaceOp['status']); ?></td><td><?php echo esc_html($workspaceOp['attempts']); ?></td><td><?php echo esc_html(OSH_Utils::jdate($workspaceOp['at'])); ?></td><td><?php echo esc_html(mb_substr($workspaceOp['error'], 0, 80)); ?></td></tr><?php endforeach; ?>
                        </tbody></table>
                    </section>
                <?php endif;
            endif;
            ?>

            <?php
            $pricingBatchId = OSH_Plugin::getText('batch_id');
            $pricingBatch = $pricingBatchId !== '' ? OSH_Batches::get($pricingBatchId) : null;
            $pricingBatchItems = $pricingBatch ? OSH_Batches::items($pricingBatchId, 200) : [];
            if ($pricingBatchId !== '') : ?>
                <section class="osh-panel" id="osh-batch-details">
                    <h2><?php echo esc_html(sprintf(__('جزئیات عملیات گروهی #%s', 'omniseller-hub'), $pricingBatchId)); ?></h2>
                    <?php if (!$pricingBatch) : ?>
                        <div class="osh-state is-warning"><strong><?php echo esc_html__('عملیات گروهی با این شناسه پیدا نشد.', 'omniseller-hub'); ?></strong></div>
                    <?php else : ?>
                        <?php $batchItemLabels = ['pending' => __('در انتظار', 'omniseller-hub'), 'done' => __('انجام‌شده', 'omniseller-hub'), 'failed' => __('ناموفق', 'omniseller-hub')]; ?>
                        <div class="osh-inline">
                            <span class="osh-pill <?php echo $pricingBatch->status === 'done' ? 'ok' : (in_array($pricingBatch->status, ['failed', 'cancelled'], true) ? 'danger' : 'muted'); ?>"><?php echo esc_html(OSH_Plugin::batchStatusLabel((string) $pricingBatch->status)); ?></span>
                            <span class="osh-pill muted"><?php echo esc_html(sprintf(__('کل %1$d · موفق %2$d · ناموفق %3$d', 'omniseller-hub'), (int) $pricingBatch->total, (int) $pricingBatch->success, (int) $pricingBatch->failed)); ?></span>
                            <span class="osh-help"><?php echo esc_html__('ایجاد:', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Utils::jdate((string) $pricingBatch->created_at)); ?> · <?php echo esc_html__('آخرین به‌روزرسانی:', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Utils::jdate((string) $pricingBatch->updated_at)); ?></span>
                        </div>
                        <div class="osh-inline">
                            <?php
                            $batchActions = [];
                            if (in_array($pricingBatch->status, ['pending', 'running'], true)) {
                                $batchActions['pause'] = __('توقف موقت', 'omniseller-hub');
                            }
                            if (in_array($pricingBatch->status, ['paused', 'failed'], true)) {
                                $batchActions['resume'] = __('ادامه', 'omniseller-hub');
                            }
                            if (in_array($pricingBatch->status, ['pending', 'running', 'paused', 'failed'], true)) {
                                $batchActions['cancel'] = __('لغو', 'omniseller-hub');
                            }
                            if ($pricingBatch->status === 'pending' || $pricingBatch->status === 'running') {
                                $batchActions['undo'] = __('بازگردانی تغییرات', 'omniseller-hub');
                            }
                            foreach ($batchActions as $actionKey => $actionLabel) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr(sprintf(__('عملیات «%s» روی این دسته اجرا شود؟', 'omniseller-hub'), $actionLabel)); ?>">
                                    <?php OSH_Plugin::nonceField('osh_batch_action'); ?>
                                    <input type="hidden" name="action" value="osh_batch_action">
                                    <input type="hidden" name="batch_id" value="<?php echo esc_attr($pricingBatchId); ?>">
                                    <input type="hidden" name="mode" value="<?php echo esc_attr($actionKey); ?>">
                                    <button class="button"><?php echo esc_html($actionLabel); ?></button>
                                </form>
                            <?php endforeach; ?>
                            <?php if ((int) $pricingBatch->failed > 0) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('موارد ناموفق این دسته دوباره تلاش شوند؟', 'omniseller-hub'); ?>">
                                    <?php OSH_Plugin::nonceField('osh_batch_retry'); ?>
                                    <input type="hidden" name="action" value="osh_batch_retry">
                                    <input type="hidden" name="batch_id" value="<?php echo esc_attr($pricingBatchId); ?>">
                                    <button class="button"><?php echo esc_html__('تلاش مجدد ناموفق‌ها', 'omniseller-hub'); ?></button>
                                </form>
                            <?php endif; ?>
                            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing')); ?>"><?php echo esc_html__('بازگشت به فهرست', 'omniseller-hub'); ?></a>
                        </div>
                        <table class="osh-table">
                            <thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت جدید', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش بعدی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th></tr></thead>
                            <tbody>
                            <?php if (!$pricingBatchItems) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('ردیفی در این عملیات نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                            <?php foreach ($pricingBatchItems as $batchItem) : ?>
                                <tr>
                                    <td><a href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing&product_id=' . (int) $batchItem->product_id)); ?>"><?php echo esc_html(get_the_title((int) $batchItem->product_id) ?: '#' . (int) $batchItem->product_id); ?></a></td>
                                    <td><?php echo esc_html((int) $batchItem->variation_id > 0 ? '#' . (int) $batchItem->variation_id : '—'); ?></td>
                                    <td><?php echo wp_kses_post(wc_price((float) $batchItem->new_price)); ?></td>
                                    <td><span class="osh-pill <?php echo $batchItem->status === 'done' ? 'ok' : ($batchItem->status === 'failed' ? 'danger' : 'muted'); ?>"><?php echo esc_html($batchItemLabels[(string) $batchItem->status] ?? (string) $batchItem->status); ?></span></td>
                                    <td><?php echo esc_html((int) $batchItem->attempts); ?></td>
                                    <td><?php echo esc_html($batchItem->next_attempt_at ? OSH_Utils::jdate((string) $batchItem->next_attempt_at) : '—'); ?></td>
                                    <td><?php echo esc_html((string) ($batchItem->error ?? '')); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php
            $catalogQ = OSH_Plugin::getText('catalog_q');
            $catalogCat = OSH_Plugin::getInt('catalog_cat', 0);
            $catalogStock = OSH_Plugin::getKey('catalog_stock');
            $catalogType = OSH_Plugin::getKey('catalog_type');
            $catalogPage = max(1, OSH_Plugin::getInt('catalog_page', 1));
            $catalogArgs = ['limit' => 20, 'page' => $catalogPage, 'return' => 'objects', 'status' => 'publish', 'paginate' => true, 'orderby' => 'ID', 'order' => 'DESC'];
            if ($catalogQ !== '') {
                $skuMatches = wc_get_products(['limit' => 10, 'return' => 'ids', 'sku' => $catalogQ]);
                // Partial SKU search is a bounded meta lookup, not a full catalog load.
                $skuLike = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s LIMIT 100", '%' . $wpdb->esc_like($catalogQ) . '%'));
                $skuMatches = array_values(array_unique(array_merge(array_map('intval', (array) $skuMatches), array_map('intval', (array) $skuLike))));
                if ($skuMatches) {
                    // Union name matches with SKU matches instead of dropping names.
                    $nameMatches = wc_get_products(array_merge($catalogArgs, [
                        's' => $catalogQ,
                        'limit' => 200,
                        'return' => 'ids',
                        'paginate' => false,
                    ]));
                    $catalogArgs['include'] = array_values(array_unique(array_merge(array_map('intval', (array) $nameMatches), $skuMatches)));
                } else {
                    $catalogArgs['s'] = $catalogQ;
                }
            }
            if ($catalogCat) {
                $catalogTerm = get_term($catalogCat, 'product_cat');
                if ($catalogTerm && !is_wp_error($catalogTerm)) {
                    $catalogArgs['category'] = [$catalogTerm->slug];
                }
            }
            if (in_array($catalogStock, ['instock', 'outofstock', 'onbackorder'], true)) {
                $catalogArgs['stock_status'] = $catalogStock;
            }
            if (in_array($catalogType, ['simple', 'variable'], true)) {
                $catalogArgs['type'] = $catalogType;
            }
            $catalog = wc_get_products($catalogArgs);
            $catalogChannelCounts = [];
            $catalogVariationCounts = [];
            $catalogCategoryNames = [];
            if ($catalog->products) {
                $catalogIds = array_map(static fn ($catalogItem) => (int) $catalogItem->get_id(), $catalog->products);
                foreach ($wpdb->get_results('SELECT product_id, COUNT(*) n FROM ' . OSH_Plugin::table('channel_prices') . ' WHERE product_id IN (' . implode(',', $catalogIds) . ') GROUP BY product_id') as $priceCountRow) {
                    $catalogChannelCounts[(int) $priceCountRow->product_id] = (int) $priceCountRow->n;
                }
                $catalogVariationCounts = array_map('count', OSH_Utils::variationChildren($catalogIds));
                update_object_term_cache($catalogIds, 'product');
                foreach ($catalogIds as $catalogId) {
                    $terms = get_the_terms($catalogId, 'product_cat');
                    $catalogCategoryNames[$catalogId] = is_array($terms) ? array_values(array_filter(array_map(static fn ($term) => (string) $term->name, $terms))) : [];
                }
            }
            $catalogBase = add_query_arg(array_filter(['page' => 'osh-pricing', 'catalog_q' => $catalogQ, 'catalog_cat' => $catalogCat ?: null, 'catalog_stock' => $catalogStock, 'catalog_type' => $catalogType]), admin_url('admin.php'));
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('کاتالوگ محصولات', 'omniseller-hub'); ?></h2>
                <form method="get" class="osh-filters">
                    <input type="hidden" name="page" value="osh-pricing">
                    <label><?php echo esc_html__('جستجوی نام یا SKU', 'omniseller-hub'); ?><input type="search" name="catalog_q" value="<?php echo esc_attr($catalogQ); ?>" placeholder="<?php echo esc_attr__('نام محصول یا SKU', 'omniseller-hub'); ?>"></label>
                    <label><?php echo esc_html__('دسته‌بندی', 'omniseller-hub'); ?><select name="catalog_cat"><option value="0"><?php echo esc_html__('همه دسته‌ها', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected($catalogCat, (int) $cat->term_id); ?>><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('موجودی', 'omniseller-hub'); ?><select name="catalog_stock"><option value=""><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><option value="instock" <?php selected($catalogStock, 'instock'); ?>><?php echo esc_html__('موجود', 'omniseller-hub'); ?></option><option value="outofstock" <?php selected($catalogStock, 'outofstock'); ?>><?php echo esc_html__('ناموجود', 'omniseller-hub'); ?></option><option value="onbackorder" <?php selected($catalogStock, 'onbackorder'); ?>><?php echo esc_html__('پیش‌سفارش', 'omniseller-hub'); ?></option></select></label>
                    <label><?php echo esc_html__('نوع', 'omniseller-hub'); ?><select name="catalog_type"><option value=""><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><option value="simple" <?php selected($catalogType, 'simple'); ?>><?php echo esc_html__('ساده', 'omniseller-hub'); ?></option><option value="variable" <?php selected($catalogType, 'variable'); ?>><?php echo esc_html__('متغیر', 'omniseller-hub'); ?></option></select></label>
                    <button class="button"><?php echo esc_html__('اعمال', 'omniseller-hub'); ?></button>
                    <?php if ($catalogQ !== '' || $catalogCat || $catalogStock !== '' || $catalogType !== '') : ?><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing')); ?>"><?php echo esc_html__('پاک کردن', 'omniseller-hub'); ?></a><?php endif; ?>
                </form>
                <table class="osh-table">
                    <thead><tr><th><input type="checkbox" data-osh-select-all="osh-bulk-price" aria-label="<?php echo esc_attr__('انتخاب همه', 'omniseller-hub'); ?>"></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th>SKU</th><th><?php echo esc_html__('دسته‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th></tr></thead>
                    <tbody>
                    <?php if (!$catalog->products) : ?><tr class="osh-empty-row"><td colspan="9"><div class="osh-empty is-compact"><?php echo esc_html__('محصولی با این فیلتر پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($catalog->products as $catalogProduct) : $catalogCats = $catalogCategoryNames[$catalogProduct->get_id()] ?? []; ?>
                        <tr>
                            <td><input type="checkbox" name="products[]" value="<?php echo esc_attr($catalogProduct->get_id()); ?>" form="osh-bulk-price" <?php checked(in_array((int) $catalogProduct->get_id(), $previewProducts, true)); ?> aria-label="<?php echo esc_attr(esc_html__('انتخاب ', 'omniseller-hub') . $catalogProduct->get_name()); ?>"></td>
                            <td><a href="<?php echo esc_url((string) get_edit_post_link($catalogProduct->get_id())); ?>"><?php echo esc_html($catalogProduct->get_name()); ?></a><small class="muted">#<?php echo esc_html($catalogProduct->get_id()); ?><?php echo $catalogProduct->is_type('variable') ? ' · ' . esc_html((int) ($catalogVariationCounts[$catalogProduct->get_id()] ?? 0)) . esc_html__(' تنوع', 'omniseller-hub') : ''; ?></small></td>
                            <td><?php echo esc_html($catalogProduct->get_sku() ?: '—'); ?></td>
                            <td><?php echo esc_html($catalogCats ? implode(esc_html__('، ', 'omniseller-hub'), array_slice($catalogCats, 0, 3)) : '—'); ?></td>
                            <td><?php echo wp_kses_post($catalogProduct->get_price_html()); ?></td>
                            <td><?php echo esc_html($catalogProduct->managing_stock() ? ($catalogProduct->get_stock_quantity() ?? '—') : OSH_Plugin::stockStatusLabel((string) $catalogProduct->get_stock_status())); ?></td>
                            <td><?php echo esc_html($catalogChannelCounts[$catalogProduct->get_id()] ?? 0); ?></td>
                            <td><span class="osh-pill <?php echo $catalogProduct->get_status() === 'publish' ? 'ok' : 'muted'; ?>"><?php echo esc_html(OSH_Plugin::productStatusLabel((string) $catalogProduct->get_status())); ?></span></td>
                            <td><a class="button" href="<?php echo esc_url((string) get_edit_post_link($catalogProduct->get_id())); ?>"><?php echo esc_html__('ویرایش', 'omniseller-hub'); ?></a> <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-pricing', 'product_id' => $catalogProduct->get_id()], admin_url('admin.php'))); ?>"><?php echo esc_html__('جزئیات', 'omniseller-hub'); ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $catalogPages = (int) $catalog->max_num_pages; if ($catalogPages > 1) : ?>
                    <div class="osh-pagination">
                        <span><?php echo esc_html(number_format_i18n($catalog->total)); ?> <?php echo esc_html__('محصول · صفحه', 'omniseller-hub'); ?> <?php echo esc_html($catalogPage); ?> <?php echo esc_html__('از', 'omniseller-hub'); ?> <?php echo esc_html($catalogPages); ?></span>
                        <?php if ($catalogPage > 1) : ?><a class="button" href="<?php echo esc_url(add_query_arg('catalog_page', $catalogPage - 1, $catalogBase)); ?>"><?php echo esc_html__('قبلی', 'omniseller-hub'); ?></a><?php endif; ?>
                        <?php if ($catalogPage < $catalogPages) : ?><a class="button" href="<?php echo esc_url(add_query_arg('catalog_page', $catalogPage + 1, $catalogBase)); ?>"><?php echo esc_html__('بعدی', 'omniseller-hub'); ?></a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>

            <?php $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('price_rules') . ' ORDER BY id DESC'); ?>
            <details class="osh-advanced">
            <summary><?php echo esc_html__('ابزار پیشرفته: قیمت اختصاصی هر کانال', 'omniseller-hub'); ?></summary>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قیمت اختصاصی هر کانال', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('مثلاً تلگرام ۵٪ گران‌تر از سایت. پس از ذخیره قاعده، «اعمال همه قواعد» را بزن.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_save_channel_rule'); ?>
                    <input type="hidden" name="action" value="osh_save_channel_rule">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?><select name="channel"><option value="telegram"><?php echo esc_html__('تلگرام', 'omniseller-hub'); ?></option><option value="bale"><?php echo esc_html__('بله', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('دسته‌بندی', 'omniseller-hub'); ?><select name="category"><option value="0"><?php echo esc_html__('همه محصولات', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>"><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('نوع', 'omniseller-hub'); ?><select name="mode"><option value="percent"><?php echo esc_html__('درصدی (+/-)', 'omniseller-hub'); ?></option><option value="fixed"><?php echo esc_html__('مبلغ ثابت (+/-)', 'omniseller-hub'); ?></option><option value="set"><?php echo esc_html__('تعیین قیمت مستقیم', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="amount" step="0.01" value="5" required></label>
                        <label><?php echo esc_html__('گردکردن به', 'omniseller-hub'); ?><input type="number" name="round" step="1" min="1" value="1000"></label>
                        <label><?php echo esc_html__('محصول خاص (اختیاری)', 'omniseller-hub'); ?><input type="number" name="product" min="0" value="0"></label>
                        <label><?php echo esc_html__('اولویت', 'omniseller-hub'); ?><input type="number" name="priority" min="0" max="1000" value="10"></label>
                    </div>
                    <button class="button button-secondary"><?php echo esc_html__('ذخیره قاعده کانال', 'omniseller-hub'); ?></button>
                </form>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('دسته', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اولویت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مقدار', 'omniseller-hub'); ?></th><th><?php echo esc_html__('گرد', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
                <?php if (!$rules) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('قاعده‌ای ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($rules as $rule) : $ruleCat = (int) $rule->category_id ? get_term((int) $rule->category_id, 'product_cat') : null; ?>
                    <tr><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $rule->channel_key)); ?></td><td><?php echo esc_html($ruleCat && !is_wp_error($ruleCat) ? $ruleCat->name : esc_html__('همه', 'omniseller-hub')); ?></td><td><?php echo esc_html($rule->priority); ?></td><td><?php echo esc_html(['percent' => esc_html__('درصدی', 'omniseller-hub'), 'fixed' => esc_html__('ثابت', 'omniseller-hub'), 'set' => esc_html__('مستقیم', 'omniseller-hub')][$rule->mode] ?? $rule->mode); ?></td><td><?php echo esc_html($rule->amount); ?></td><td><?php echo esc_html($rule->round_to); ?></td>
                    <td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این قاعدهٔ قیمت کانال حذف شود؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_delete_channel_rule'); ?><input type="hidden" name="action" value="osh_delete_channel_rule"><input type="hidden" name="rule_id" value="<?php echo esc_attr($rule->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline" data-osh-confirm="<?php echo esc_attr__('همهٔ قواعد قیمت کانال اعمال شوند؟', 'omniseller-hub'); ?>">
                    <?php OSH_Plugin::nonceField('osh_apply_channel_rules'); ?>
                    <input type="hidden" name="action" value="osh_apply_channel_rules">
                    <button class="button button-primary"><?php echo esc_html__('اعمال همه قواعد روی قیمت کانال‌ها', 'omniseller-hub'); ?></button>
                </form>
                <?php if (get_option('osh_last_channel_batch_id')) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline" data-osh-confirm="<?php echo esc_attr__('آخرین تغییر قیمت کانال‌ها بازگردانی شود؟', 'omniseller-hub'); ?>">
                        <?php OSH_Plugin::nonceField('osh_undo_channel_prices'); ?>
                        <input type="hidden" name="action" value="osh_undo_channel_prices">
                        <button class="button"><?php echo esc_html__('↩ بازگردانی آخرین تغییر قیمت کانال‌ها', 'omniseller-hub'); ?></button>
                    </form>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                    <?php OSH_Plugin::nonceField('osh_preview_channel_rules'); ?>
                    <input type="hidden" name="action" value="osh_preview_channel_rules">
                    <button class="button"><?php echo esc_html__('پیش‌نمایش قواعد کانال (با دلیل انتخاب)', 'omniseller-hub'); ?></button>
                </form>
                <?php $channelPreview = get_transient('osh_channel_preview_' . get_current_user_id()); ?>
                <?php if ($channelPreview) : ?>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('مورد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت پایه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت نهایی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قانون برنده', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php foreach ($channelPreview as $row) : ?><tr><td><?php echo esc_html($row['label']); ?></td><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $row['channel'])); ?></td><td><?php echo wp_kses_post(wc_price($row['base'])); ?></td><td><?php echo wp_kses_post(wc_price($row['price'])); ?></td><td><?php echo esc_html($row['reason']); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </section>
            </details>

            <?php
        });
    }

    /** Product workspace: change or remove the channel photo and video. */
    public static function productMediaPanel(WC_Product $product): void
    {
        global $wpdb;
        $productId = (int) $product->get_id();
        $media = OSH_Media::mediaFor($product);
        $photo = $media['photo'];
        $video = $media['video'];
        $rawVideoUrl = trim((string) get_post_meta($productId, OSH_Media::META_VIDEO_URL, true));
        $videoId = (int) get_post_meta($productId, OSH_Media::META_VIDEO_ID, true);
        $publishedStates = array_values(array_filter(
            $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('channel_product_state') . " WHERE product_id = %d AND state = 'published' AND remote_id <> ''", $productId)) ?: [],
            static fn ($row) => in_array((string) $row->channel_key, OSH_Plugin::messagingChannelKeys(), true)
        ));
        ?>
        <div class="osh-media-panel" id="osh-product-media">
            <h3><?php echo esc_html__('عکس و ویدیوی محصول', 'omniseller-hub'); ?></h3>
            <p class="osh-help">
                <?php echo esc_html__('هر پیام کانال یکی از این حالت‌ها را دارد:', 'omniseller-hub'); ?>
                <span class="osh-pill muted"><?php echo esc_html__('ویدیو + کپشن', 'omniseller-hub'); ?></span>
                <span class="osh-pill muted"><?php echo esc_html__('تصویر + کپشن', 'omniseller-hub'); ?></span>
                <span class="osh-pill muted"><?php echo esc_html__('فقط متن', 'omniseller-hub'); ?></span><?php echo esc_html__('.
                حالت فعلی این محصول:', 'omniseller-hub'); ?> <strong><?php echo esc_html(OSH_Media::modeLabel((string) $media['mode'])); ?></strong><?php echo esc_html__('.
                عکس فقط JPG، PNG یا WebP و ویدیو فقط MP4/M4V/MOV/WEBM یا لینک مستقیم فایل است؛ SVG و لینک صفحه (مثل یوتیوب) پذیرفته نمی‌شود.', 'omniseller-hub'); ?>
            </p>
            <?php if (!empty($media['warnings'])) : ?>
                <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('هشدار رسانه', 'omniseller-hub'); ?></span> <?php echo esc_html(implode(' ', (array) $media['warnings'])); ?></p>
            <?php endif; ?>
            <p class="osh-help"><span class="osh-pill muted"><?php echo esc_html__('راهنما', 'omniseller-hub'); ?></span>
                <?php echo esc_html__('با ویرایش کپشن، عکس یا ویدیوی پیام قبلی عوض نمی‌شود؛ برای تغییر رسانه، اول پیام قبلی را از کانال بردار و بعد محصول را دوباره منتشر کن.', 'omniseller-hub'); ?>
                <?php if ($publishedStates) : ?>
                    <?php echo esc_html__('این محصول در', 'omniseller-hub'); ?>
                    <?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), array_map(static fn ($row) => OSH_Plugin::channelLabel((string) $row->channel_key), $publishedStates))); ?>
                    <?php echo esc_html__('منتشر شده است.', 'omniseller-hub'); ?>
                <?php endif; ?>
            </p>
            <div class="osh-grid two">
                <div>
                    <h4><?php echo esc_html__('عکس محصول', 'omniseller-hub'); ?></h4>
                    <?php if (!empty($photo['present']) && empty($photo['ok'])) : ?>
                        <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('عکس فعلی قابل ارسال نیست', 'omniseller-hub'); ?></span> <?php echo esc_html((string) $photo['error']); ?></p>
                    <?php elseif (!empty($photo['ok'])) : ?>
                        <img class="osh-preview-img" src="<?php echo esc_url((string) $photo['url']); ?>" alt="" data-osh-photo-preview loading="lazy" decoding="async">
                    <?php else : ?>
                        <p class="muted"><?php echo esc_html__('این محصول عکس ندارد؛ پیام متنی ارسال می‌شود.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <h4><?php echo esc_html__('ویدیو محصول', 'omniseller-hub'); ?></h4>
                    <?php if (!empty($video['present']) && empty($video['ok'])) : ?>
                        <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('ویدیوی فعلی قابل ارسال نیست', 'omniseller-hub'); ?></span> <?php echo esc_html((string) $video['error']); ?></p>
                    <?php elseif (!empty($video['ok'])) : ?>
                        <video class="osh-preview-img" src="<?php echo esc_url((string) $video['url']); ?>" controls preload="metadata"></video>
                        <p class="osh-help"><?php echo esc_html__('ویدیو در پیام کانال بر عکس اولویت دارد؛ برای ارسال عکس، ابتدا ویدیو را حذف کن.', 'omniseller-hub'); ?></p>
                    <?php else : ?>
                        <p class="muted"><?php echo esc_html__('ویدیویی برای این محصول ثبت نشده است.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" class="osh-form">
                <?php OSH_Plugin::nonceField('osh_save_product_media'); ?>
                <input type="hidden" name="action" value="osh_save_product_media">
                <input type="hidden" name="product_id" value="<?php echo esc_attr($productId); ?>">
                <div class="osh-fields">
                    <label><?php echo esc_html__('بارگذاری عکس جدید (JPG، PNG یا WebP، حداکثر ۱۰ مگابایت)', 'omniseller-hub'); ?>
                        <input type="file" name="photo_upload" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp">
                    </label>
                    <label><?php echo esc_html__('یا انتخاب عکس از کتابخانه رسانه', 'omniseller-hub'); ?>
                        <span class="osh-inline">
                            <input type="hidden" id="osh-photo-id" name="photo_id" value="<?php echo esc_attr((int) ($photo['id'] ?? $product->get_image_id())); ?>">
                            <button type="button" class="button" data-osh-media-picker="osh-photo-id" data-osh-kind="image" data-osh-preview="osh-photo-preview"><?php echo esc_html__('انتخاب از کتابخانه رسانه', 'omniseller-hub'); ?></button>
                            <img id="osh-photo-preview" class="osh-media-thumb" src="<?php echo esc_url(!empty($photo['ok']) ? (string) $photo['url'] : ''); ?>" alt="" loading="lazy" decoding="async" <?php echo empty($photo['ok']) ? 'hidden' : ''; ?>>
                        </span>
                    </label>
                    <label><?php echo esc_html__('بارگذاری ویدیو جدید (MP4/M4V/MOV/WEBM، حداکثر ۵۰ مگابایت)', 'omniseller-hub'); ?>
                        <input type="file" name="video_upload" accept="video/mp4,video/quicktime,video/webm,.mp4,.m4v,.mov,.webm">
                    </label>
                    <label><?php echo esc_html__('یا لینک مستقیم فایل ویدیو', 'omniseller-hub'); ?>
                        <input type="url" name="video_url" value="<?php echo esc_attr($rawVideoUrl); ?>" placeholder="https://example.com/video.mp4" dir="ltr">
                    </label>
                    <label><?php echo esc_html__('یا انتخاب ویدیو از کتابخانه رسانه', 'omniseller-hub'); ?>
                        <span class="osh-inline">
                            <input type="hidden" id="osh-video-id" name="video_id" value="<?php echo esc_attr($videoId); ?>">
                            <button type="button" class="button" data-osh-media-picker="osh-video-id" data-osh-kind="video"><?php echo esc_html__('انتخاب از کتابخانه رسانه', 'omniseller-hub'); ?></button>
                        </span>
                    </label>
                </div>
                <div class="osh-inline">
                    <label class="osh-check"><input type="checkbox" name="remove_photo" value="1"> <?php echo esc_html__('حذف عکس محصول', 'omniseller-hub'); ?></label>
                    <label class="osh-check"><input type="checkbox" name="remove_video" value="1"> <?php echo esc_html__('حذف ویدیو محصول', 'omniseller-hub'); ?></label>
                </div>
                <button class="button button-primary"><?php echo esc_html__('ذخیره عکس و ویدیو', 'omniseller-hub'); ?></button>
            </form>
        </div>
        <?php
    }

    /** Saves product photo/video with capability, nonce, validation, audit and atomic apply. */
    public static function saveProductMedia(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_product_media');
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-pricing', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $productId = OSH_Plugin::postAbsint('product_id', 0);
        $product = wc_get_product($productId);
        if (!$product) {
            OSH_Plugin::redirect('osh-pricing', __('محصول پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $errors = [];
        $photoPlan = ['action' => 'unchanged', 'id' => 0];
        $videoPlan = ['action' => 'unchanged', 'id' => 0, 'url' => ''];
        $uploadedIds = [];

        // ---- plan photo (no product change yet) ----
        if (OSH_Plugin::postBool('remove_photo')) {
            if ((int) $product->get_image_id() > 0) {
                $photoPlan = ['action' => 'removed', 'id' => 0];
            }
        } else {
            $uploadedPhoto = OSH_Plugin::hasUpload('photo_upload');
            $newPhotoId = 0;
            if ($uploadedPhoto) {
                if (!current_user_can('upload_files')) {
                    $errors[] = __('اجازه بارگذاری فایل در کتابخانه رسانه را نداری.', 'omniseller-hub');
                } else {
                    $upload = OSH_Media::handleUpload('photo_upload', $productId, 'photo');
                    if (empty($upload['ok'])) {
                        $errors[] = (string) ($upload['error'] ?? __('بارگذاری عکس ناموفق بود.', 'omniseller-hub'));
                    } else {
                        $newPhotoId = (int) ($upload['id'] ?? 0);
                        $uploadedIds[] = $newPhotoId;
                    }
                }
            } else {
                $picked = OSH_Plugin::postAbsint('photo_id', 0);
                if ($picked > 0 && $picked !== (int) $product->get_image_id()) {
                    $newPhotoId = $picked;
                }
            }
            if ($newPhotoId > 0) {
                $check = OSH_Media::photoAttachment($newPhotoId);
                if (empty($check['ok'])) {
                    $errors[] = (string) $check['error'];
                } else {
                    $photoPlan = ['action' => 'updated', 'id' => $newPhotoId];
                }
            }
        }

        // ---- plan video (no meta change yet) ----
        $existingUrl = trim((string) get_post_meta($productId, OSH_Media::META_VIDEO_URL, true));
        $existingId = (int) get_post_meta($productId, OSH_Media::META_VIDEO_ID, true);
        if (OSH_Plugin::postBool('remove_video')) {
            if ($existingUrl !== '' || $existingId > 0) {
                $videoPlan = ['action' => 'removed', 'id' => 0, 'url' => ''];
            }
        } else {
            $uploadedVideo = OSH_Plugin::hasUpload('video_upload');
            $urlInput = trim(OSH_Plugin::postInput('video_url'));
            if ($uploadedVideo) {
                if (!current_user_can('upload_files')) {
                    $errors[] = __('اجازه بارگذاری فایل در کتابخانه رسانه را نداری.', 'omniseller-hub');
                } else {
                    $upload = OSH_Media::handleUpload('video_upload', $productId, 'video');
                    if (empty($upload['ok'])) {
                        $errors[] = (string) ($upload['error'] ?? __('بارگذاری ویدیو ناموفق بود.', 'omniseller-hub'));
                    } else {
                        $newVideoId = (int) ($upload['id'] ?? 0);
                        $uploadedIds[] = $newVideoId;
                        $videoPlan = ['action' => 'updated', 'id' => $newVideoId, 'url' => ''];
                    }
                }
            } elseif ($urlInput !== '' && $urlInput !== $existingUrl) {
                $checked = OSH_Media::validateVideoUrl($urlInput);
                if (empty($checked['ok'])) {
                    $errors[] = (string) $checked['error'];
                } else {
                    $videoPlan = ['action' => 'updated', 'id' => 0, 'url' => (string) $checked['url']];
                }
            } elseif ($urlInput === '' || $urlInput === $existingUrl) {
                $picked = OSH_Plugin::postAbsint('video_id', 0);
                if ($picked > 0 && $picked !== $existingId) {
                    $check = OSH_Media::videoAttachment($picked);
                    if (empty($check['ok'])) {
                        $errors[] = (string) $check['error'];
                    } else {
                        $videoPlan = ['action' => 'updated', 'id' => $picked, 'url' => ''];
                    }
                }
            }
        }

        if ($errors) {
            foreach (array_filter($uploadedIds) as $uploadedId) {
                wp_delete_attachment((int) $uploadedId, true);
            }
            OSH_Plugin::audit('product_media_rejected', 'product', $productId, ['errors' => $errors]);
            OSH_Plugin::redirect('osh-pricing', implode(' ', array_unique($errors)), 'error', ['product_id' => $productId]);
        }

        $changed = false;
        if ($photoPlan['action'] === 'removed') {
            $product->set_image_id(0);
            $product->save();
            $changed = true;
        } elseif ($photoPlan['action'] === 'updated') {
            $product->set_image_id((int) $photoPlan['id']);
            $product->save();
            $changed = true;
        }
        if ($videoPlan['action'] === 'removed') {
            delete_post_meta($productId, OSH_Media::META_VIDEO_URL);
            delete_post_meta($productId, OSH_Media::META_VIDEO_ID);
            $changed = true;
        } elseif ($videoPlan['action'] === 'updated') {
            if ($videoPlan['url'] !== '') {
                delete_post_meta($productId, OSH_Media::META_VIDEO_ID);
                update_post_meta($productId, OSH_Media::META_VIDEO_URL, (string) $videoPlan['url']);
            } else {
                delete_post_meta($productId, OSH_Media::META_VIDEO_URL);
                update_post_meta($productId, OSH_Media::META_VIDEO_ID, (int) $videoPlan['id']);
            }
            $changed = true;
        }

        if ($changed) {
            OSH_Queue::queueChannelSync($productId);
            OSH_Plugin::audit('product_media_saved', 'product', $productId, ['photo' => $photoPlan['action'], 'video' => $videoPlan['action']]);
        }
        $fresh = wc_get_product($productId);
        $mode = $fresh ? (string) OSH_Media::mediaFor($fresh)['mode'] : 'text';
        $notice = $changed
            ? __('عکس/ویدیوی محصول ذخیره شد (حالت فعلی پیام: ', 'omniseller-hub') . OSH_Media::modeLabel($mode) . ').'
            : __('تغییری در عکس یا ویدیوی محصول ثبت نشد.', 'omniseller-hub');
        OSH_Plugin::redirect('osh-pricing', $notice, 'success', ['product_id' => $productId]);
    }

    /**
     * Bounded product picker data for admin forms. Only one page is loaded;
     * explicit selections stay visible when editing. Additional products are
     * found through the AJAX search endpoint instead of loading the catalog.
     *
     * @param int[] $include
     * @param string[] $status
     * @return WC_Product[]
     */
    public static function pickerProducts(array $include = [], array $status = ['publish'], int $limit = 100): array
    {
        if (!OSH_Plugin::wooActive()) {
            return [];
        }
        $limit = max(1, min(500, (int) apply_filters('osh_admin_picker_limit', $limit)));
        $result = wc_get_products([
            'limit' => $limit,
            'return' => 'objects',
            'status' => $status,
            'orderby' => 'title',
            'order' => 'ASC',
            'paginate' => true,
        ]);
        $products = is_object($result) && isset($result->products) ? (array) $result->products : (array) $result;
        $loaded = array_map(static fn ($product) => (int) $product->get_id(), $products);
        $include = array_values(array_unique(array_filter(array_map('intval', $include))));
        foreach (array_chunk($include, 100) as $chunk) {
            $extra = wc_get_products(['include' => $chunk, 'limit' => count($chunk), 'return' => 'objects']);
            foreach ((array) $extra as $product) {
                if ($product instanceof WC_Product && !in_array((int) $product->get_id(), $loaded, true)) {
                    $products[] = $product;
                    $loaded[] = (int) $product->get_id();
                }
            }
        }
        return $products;
    }

    /** AJAX product search for bounded admin pickers (never returns the catalog). */
    public static function ajaxProductSearch(): void
    {
        check_ajax_referer('osh_product_search', 'nonce');
        if (!current_user_can(OSH_Plugin::CAP)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست', 'omniseller-hub')], 403);
        }
        if (!OSH_Plugin::wooActive()) {
            wp_send_json_success(['products' => []]);
        }
        $term = OSH_Plugin::getText('term');
        $status = OSH_Plugin::getKey('status', 'publish');
        $statuses = $status === 'any' ? ['publish', 'draft', 'private'] : ['publish'];
        $limit = max(1, min(50, (int) apply_filters('osh_admin_picker_search_limit', 30)));
        $result = wc_get_products([
            'limit' => $limit,
            'return' => 'objects',
            'status' => $statuses,
            'orderby' => 'title',
            'order' => 'ASC',
            'paginate' => true,
            's' => $term,
        ]);
        $products = is_object($result) && isset($result->products) ? (array) $result->products : (array) $result;
        $rows = [];
        foreach ($products as $product) {
            $variations = [];
            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $variationId) {
                    $variation = wc_get_product($variationId);
                    if ($variation) {
                        $variations[] = [
                            'id' => (int) $variationId,
                            'pair' => (int) $product->get_id() . ':' . (int) $variationId,
                            'label' => $product->get_name() . ' / ' . $variation->get_name(),
                        ];
                    }
                }
            }
            $rows[] = ['id' => (int) $product->get_id(), 'name' => $product->get_name(), 'variations' => $variations];
        }
        wp_send_json_success(['products' => $rows, 'term' => $term]);
    }

    public static function pageInventory(): void
    {
        OSH_Admin_UI::shell(__('موجودی', 'omniseller-hub'), __('موجودی مرکزی، رزرو و هشدار کم‌موجودی', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $rows = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('inventory') . " WHERE warehouse = 'main' ORDER BY updated_at DESC LIMIT 50");
            $inventoryProducts = self::pickerProducts();
            $low = wc_get_products(['limit' => 12, 'return' => 'objects', 'stock_status' => 'instock', 'orderby' => 'meta_value_num', 'meta_key' => '_stock', 'order' => 'ASC']);
            $ledgerRows = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('stock_ledger') . " WHERE warehouse = 'main' ORDER BY id DESC LIMIT 25");
            $ledgerLabels = ['opening' => __('افتتاحیه', 'omniseller-hub'), 'sync' => __('همگام‌سازی', 'omniseller-hub'), 'woo_stock_sync' => __('تغییر ووکامرس', 'omniseller-hub'), 'repair' => __('اصلاح مغایرت', 'omniseller-hub'), 'adjust' => __('تعدیل', 'omniseller-hub'), 'reserve' => __('رزرو', 'omniseller-hub'), 'release' => __('آزادسازی', 'omniseller-hub')];
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                <?php OSH_Plugin::nonceField('osh_sync_inventory'); ?>
                <input type="hidden" name="action" value="osh_sync_inventory">
                <button class="button button-primary"><?php echo esc_html__('همگام‌سازی موجودی از ووکامرس', 'omniseller-hub'); ?></button>
            </form>
            <p class="muted"><?php echo esc_html__('موجودی مرکزی آینه موجودی ووکامرس است و تغییر آن فقط از طریق موجودی محصول در ووکامرس انجام می‌شود؛ ابزار تعدیل زیر همان مسیر رسمی ووکامرس را می‌نویسد.', 'omniseller-hub'); ?></p>
            <details class="osh-advanced">
            <summary><?php echo esc_html__('ابزار پیشرفته: تعدیل موجودی مرکزی', 'omniseller-hub'); ?></summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form osh-panel">
                <?php OSH_Plugin::nonceField('osh_adjust_inventory'); ?>
                <input type="hidden" name="action" value="osh_adjust_inventory">
                <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="osh-inventory-product">
                <div class="osh-fields">
                    <label><?php echo esc_html__('محصول', 'omniseller-hub'); ?><select id="osh-inventory-product" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($inventoryProducts as $inventoryProduct) : ?><option value="<?php echo esc_attr($inventoryProduct->get_id()); ?>"><?php echo esc_html($inventoryProduct->get_name()); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('شناسه تنوع (اختیاری)', 'omniseller-hub'); ?><input type="number" name="variation_id" min="0" value="0"></label>
                    <label><?php echo esc_html__('تغییر تعداد (+/-)', 'omniseller-hub'); ?><input type="number" name="delta" value="1" step="1" required></label>
                    <label><?php echo esc_html__('دلیل', 'omniseller-hub'); ?><input type="text" name="reason" maxlength="120" placeholder="<?php echo esc_attr__('مثلاً ورود خرید جدید', 'omniseller-hub'); ?>"></label>
                </div>
                <button class="button button-secondary"><?php echo esc_html__('تعدیل موجودی مرکزی', 'omniseller-hub'); ?></button>
            </form>
            </details>
            <div class="osh-grid two">
                <section class="osh-panel"><h2><?php echo esc_html__('موجودی مرکزی', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزرو', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$rows) : ?><tr class="osh-empty-row"><td colspan="3"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز همگام‌سازی نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($rows as $row) : ?><tr><td><a href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing&product_id=' . (int) $row->product_id)); ?>"><?php echo esc_html(get_the_title((int) $row->product_id) ?: '#' . (int) $row->product_id); ?></a><?php echo $row->variation_id ? ' / ' . esc_html(get_the_title((int) $row->variation_id) ?: '#' . (int) $row->variation_id) : ''; ?></td><td><?php echo esc_html($row->qty); ?></td><td><?php echo esc_html($row->reserved); ?></td></tr><?php endforeach; ?>
                </tbody></table></section>
                <section class="osh-panel"><h2><?php echo esc_html__('کم‌موجودها', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$low) : ?><tr class="osh-empty-row"><td colspan="3"><div class="osh-empty is-compact"><?php echo esc_html__('محصول کم‌موجودی پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($low as $product) : ?><tr><td><?php echo esc_html($product->get_name()); ?></td><td><?php echo esc_html($product->get_stock_quantity() ?? '—'); ?></td><td><?php echo wp_kses_post($product->get_price_html()); ?></td></tr><?php endforeach; ?>
                </tbody></table></section>
            </div>
            <details class="osh-advanced">
            <summary><?php echo esc_html__('گردش اخیر موجودی', 'omniseller-hub'); ?></summary>
            <section class="osh-panel"><h2><?php echo esc_html__('گردش اخیر موجودی', 'omniseller-hub'); ?></h2>
            <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رویداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزرو', 'omniseller-hub'); ?></th></tr></thead><tbody>
            <?php if (!$ledgerRows) : ?><tr class="osh-empty-row"><td colspan="5"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز حرکتی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
            <?php foreach ($ledgerRows as $ledgerRow) : ?><tr><td><?php echo esc_html(OSH_Utils::jdate($ledgerRow->created_at)); ?></td><td><?php echo esc_html(get_the_title((int) $ledgerRow->product_id) ?: '#' . (int) $ledgerRow->product_id); ?><?php echo $ledgerRow->variation_id ? ' / ' . esc_html(get_the_title((int) $ledgerRow->variation_id) ?: '#' . (int) $ledgerRow->variation_id) : ''; ?></td><td><?php echo esc_html($ledgerLabels[$ledgerRow->event] ?? $ledgerRow->event); ?></td><td><?php echo esc_html($ledgerRow->qty_before . ' → ' . $ledgerRow->qty_after); ?></td><td><?php echo esc_html($ledgerRow->reserved_before . ' → ' . $ledgerRow->reserved_after); ?></td></tr><?php endforeach; ?>
            </tbody></table></section>
            </details>
            <?php
        });
    }

    public static function applyPricing(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_apply_pricing');
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-pricing', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $modeRaw = OSH_Plugin::postInput('mode', 'percent');
        $mode = $modeRaw === 'fixed' ? 'fixed' : ($modeRaw === 'set' ? 'set' : 'percent');
        $amountValue = OSH_Plugin::postFiniteNumber('amount');
        if ($amountValue === null) {
            OSH_Plugin::redirect('osh-pricing', __('مقدار تغییر قیمت نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $directionRaw = OSH_Plugin::postKey('direction', '');
        $direction = in_array($directionRaw, ['increase', 'decrease'], true)
            ? $directionRaw
            : ($mode === 'set' ? 'increase' : ($amountValue < 0 ? 'decrease' : 'increase'));
        // Direction is explicit in the UI; a legacy signed amount without a
        // direction keeps its old meaning. Direct "set" always targets a price.
        $amount = ($mode === 'set' || $direction === 'increase') ? abs($amountValue) : -abs($amountValue);
        $amount = $mode === 'percent' ? max(-95, min(500, $amount)) : max(-1.0e12, min(1.0e12, $amount));
        $round = max(1, min(1_000_000, OSH_Plugin::postInt('round', 1000)));

        $categoriesProvided = OSH_Plugin::postInput('categories_provided', '') === '1' || array_key_exists('categories', $_POST);
        $postedCategoryIds = OSH_Plugin::postIdList('categories');
        if (!$postedCategoryIds && !$categoriesProvided) {
            $legacyCategory = OSH_Plugin::postInt('category', 0);
            if ($legacyCategory !== 0) {
                $postedCategoryIds = [$legacyCategory];
            }
        }
        $selected = array_values(array_unique(array_map('intval', OSH_Plugin::postIdList('products'))));
        sort($selected);
        if ($selected) {
            // Selected catalog products win over category selection, matching the UI.
            $postedCategoryIds = [];
        }
        $categoryCheck = OSH_Plugin::validatePriceCategory($postedCategoryIds);
        if (!$categoryCheck['ok']) {
            OSH_Plugin::redirect('osh-pricing', $categoryCheck['error'], 'error');
        }
        $categoryIds = array_values(array_map('intval', $categoryCheck['ids']));
        sort($categoryIds);
        $category = $categoryIds[0] ?? 0;
        $phase = OSH_Plugin::postInput('phase', 'preview') === 'apply' ? 'apply' : 'preview';
        $options = [
            'mode' => $mode,
            'direction' => $direction,
            'amount' => $amount,
            'round' => $round,
            'category' => $category,
            'categories' => $categoryIds,
            'productIds' => $selected,
        ];
        $signaturePayload = ['mode' => $mode, 'direction' => $direction, 'amount' => $amount, 'round' => $round, 'categories' => $categoryIds, 'products' => $selected];
        $signature = md5((string) wp_json_encode($signaturePayload));

        if ($phase === 'preview') {
            $result = self::applyPriceBatch($options + ['dryRun' => true]);
            if (!empty($result['error'])) {
                OSH_Plugin::redirect('osh-pricing', $result['error'], 'error');
            }
            $token = wp_generate_password(32, false, false);
            set_transient('osh_price_preview_' . get_current_user_id(), [
                'params' => [
                    'mode' => $mode,
                    'direction' => $direction,
                    'amount' => $amount,
                    'round' => $round,
                    'category' => $category,
                    'categories' => $categoryIds,
                    'products' => $selected,
                    'selected' => count($selected),
                    'at' => current_time('mysql')
                ],
                'signature' => $signature,
                'token' => $token,
                'rows' => $result['rows'],
                'truncated' => !empty($result['truncated'])
            ], 10 * MINUTE_IN_SECONDS);
            OSH_Plugin::redirect('osh-pricing', sprintf(__('پیش‌نمایش %d مورد آماده است؛ موارد دلخواه را انتخاب و اعمال کن.', 'omniseller-hub'), count($result['rows'])));
        }

        $lock = OSH_DB::acquireLock('price_apply_' . get_current_user_id(), 5);
        if ($lock === '') {
            OSH_Plugin::redirect('osh-pricing', __('عملیات اعمال قیمت هم‌اکنون در حال انجام است؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub'), 'error');
        }
        try {
            $preview = get_transient('osh_price_preview_' . get_current_user_id());
            if (!is_array($preview) || ($preview['signature'] ?? '') !== $signature) {
                OSH_Plugin::redirect('osh-pricing', __('اول پیش‌نمایش همین تنظیمات را بگیر و بعد اعمال کن.', 'omniseller-hub'), 'error');
            }
            $postedToken = OSH_Plugin::postInput('preview_token', '');
            $previewToken = (string) ($preview['token'] ?? '');
            // The token is bound to the preview form; legacy callers that do not
            // send it still need the signature + freshness checks below.
            if ($postedToken !== '' && ($previewToken === '' || !hash_equals($previewToken, $postedToken))) {
                OSH_Plugin::redirect('osh-pricing', __('نشانه پیش‌نمایش معتبر نیست؛ دوباره پیش‌نمایش بگیر.', 'omniseller-hub'), 'error');
            }
            $previewRows = is_array($preview['rows'] ?? null) ? $preview['rows'] : [];
            $rowsByKey = [];
            foreach ($previewRows as $previewRow) {
                $previewKey = (string) ($previewRow['key'] ?? ((int) ($previewRow['id'] ?? 0) . ':' . (int) ($previewRow['variation_id'] ?? 0)));
                $rowsByKey[$previewKey] = $previewRow;
            }
            $selectionProvided = array_key_exists('keys', $_POST) || OSH_Plugin::postInput('selection_provided', '') === '1';
            if ($selectionProvided) {
                $selectedKeys = [];
                foreach (OSH_Plugin::postArray('keys') as $rawKey) {
                    if (!is_scalar($rawKey)) {
                        OSH_Plugin::redirect('osh-pricing', __('انتخاب ارسالی نامعتبر است؛ دوباره پیش‌نمایش بگیر.', 'omniseller-hub'), 'error');
                    }
                    $keyText = trim((string) $rawKey);
                    if (!preg_match('/^\d+:\d+$/D', $keyText) || !isset($rowsByKey[$keyText])) {
                        delete_transient('osh_price_preview_' . get_current_user_id());
                        OSH_Plugin::redirect('osh-pricing', __('این پیش‌نمایش با انتخاب فعلی هم‌خوان نیست؛ دوباره پیش‌نمایش بگیر.', 'omniseller-hub'), 'error');
                    }
                    if ((string) ($rowsByKey[$keyText]['skip'] ?? '') !== '') {
                        OSH_Plugin::redirect('osh-pricing', sprintf(__('مورد «%s» قابل اعمال نیست: %s', 'omniseller-hub'), (string) ($rowsByKey[$keyText]['name'] ?? $keyText), (string) $rowsByKey[$keyText]['skip']), 'error');
                    }
                    $selectedKeys[$keyText] = true;
                }
                $selectedKeys = array_keys($selectedKeys);
                if (!$selectedKeys) {
                    OSH_Plugin::redirect('osh-pricing', __('هیچ موردی برای اعمال انتخاب نشده است.', 'omniseller-hub'), 'error');
                }
            } else {
                // Backwards-compatible handler contract: without a posted
                // selection apply every eligible row of the previewed plan.
                $selectedKeys = [];
                foreach ($previewRows as $previewRow) {
                    $previewKey = (string) ($previewRow['key'] ?? ((int) ($previewRow['id'] ?? 0) . ':' . (int) ($previewRow['variation_id'] ?? 0)));
                    if ((string) ($previewRow['skip'] ?? '') === '' && (!array_key_exists('changed', $previewRow) || $previewRow['changed'])) {
                        $selectedKeys[] = $previewKey;
                    }
                }
            }
            if (!$selectedKeys) {
                OSH_Plugin::redirect('osh-pricing', __('مورد قابل اعمالی در این پیش‌نمایش نیست.', 'omniseller-hub'), 'error');
            }
            $expected = [];
            foreach ($selectedKeys as $selectedKey) {
                $row = $rowsByKey[$selectedKey];
                $expected[$selectedKey] = [
                    'old' => (float) ($row['old'] ?? 0),
                    'sale' => (string) ($row['old_sale'] ?? '')
                ];
            }
            // Consume the preview before queueing so a double submit or reload
            // cannot apply the same previewed price change twice.
            delete_transient('osh_price_preview_' . get_current_user_id());
            $result = self::applyPriceBatch($options + [
                'dryRun' => false,
                'selectedKeys' => $selectedKeys,
                'expected' => $expected
            ]);
            if (empty($result['batchId'])) {
                $error = (string) ($result['error'] ?? __('موردی برای اعمال نبود.', 'omniseller-hub'));
                OSH_Plugin::redirect('osh-pricing', $error, 'error');
            }
            update_option('osh_last_batch_id', $result['batchId'], false);
            $selectedCount = count($selectedKeys);
            $skippedSelected = max(0, $selectedCount - (int) $result['queued']);
            OSH_Plugin::audit('pricing_applied', 'product_batch', 0, [
                'batch' => $result['batchId'],
                'mode' => $mode,
                'direction' => $direction,
                'amount' => $amount,
                'round' => $round,
                'category' => $category,
                'categories' => $categoryIds,
                'selected' => $selectedCount,
                'queued' => $result['queued'],
                'skipped' => $skippedSelected
            ]);
            OSH_Plugin::redirect('osh-pricing', sprintf(__('%1$d مورد در صف اعمال قرار گرفت؛ %2$d مورد انتخاب‌شده رد یا بدون تغییر ماند (دسته %3$s).', 'omniseller-hub'), $result['queued'], $skippedSelected, $result['batchId']), 'success', ['selection_cleared' => '1']);
        } finally {
            OSH_DB::releaseLock($lock);
        }
    }

    /**
     * Computes a price batch for simple products and every variation, and in
     * apply mode queues only the selected eligible rows as a durable batch.
     * Options: mode, direction, amount, round, category/categories, productIds,
     * productId, min/max, dryRun, selectedKeys and expected snapshots.
     *
     * @return array{batchId: string, rows: array, applied: bool, queued: int, error?: string, truncated?: bool, stale?: bool}
     */
    public static function applyPriceBatch(array $options): array
    {
        $mode = in_array($options['mode'] ?? 'percent', ['percent', 'fixed', 'set'], true) ? (string) $options['mode'] : 'percent';
        $amountValue = self::parseFiniteNumber($options['amount'] ?? 0);
        if ($amountValue === null) {
            return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'error' => __('مقدار تغییر قیمت نامعتبر است.', 'omniseller-hub')];
        }
        $direction = (string) ($options['direction'] ?? '');
        if (in_array($direction, ['increase', 'decrease'], true)) {
            $amount = ($mode === 'set' || $direction === 'increase') ? abs($amountValue) : -abs($amountValue);
        } else {
            $amount = $amountValue;
        }
        $amount = $mode === 'percent' ? max(-95, min(500, $amount)) : max(-1.0e12, min(1.0e12, $amount));
        $round = max(1, (int) ($options['round'] ?? 1000));
        if (array_key_exists('categories', $options) && is_array($options['categories'])) {
            $categoryInput = $options['categories'];
        } else {
            $categoryInput = (int) ($options['category'] ?? 0);
        }
        $productId = (int) ($options['productId'] ?? 0);
        $productIds = array_values(array_filter(array_map('intval', (array) ($options['productIds'] ?? []))));
        $min = max(0, (float) ($options['min'] ?? 0));
        $max = isset($options['max']) ? (float) $options['max'] : null;
        $dryRun = !empty($options['dryRun']);
        $categoryCheck = self::validatePriceCategory($categoryInput);
        if (!$categoryCheck['ok']) {
            return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'error' => $categoryCheck['error']];
        }
        $selectedKeysProvided = array_key_exists('selectedKeys', $options) && is_array($options['selectedKeys']);
        $selectedKeys = [];
        if ($selectedKeysProvided) {
            foreach ($options['selectedKeys'] as $rawKey) {
                $keyText = is_scalar($rawKey) ? trim((string) $rawKey) : '';
                if (preg_match('/^\d+:\d+$/D', $keyText)) {
                    $selectedKeys[$keyText] = true;
                }
            }
            if (!$selectedKeys) {
                return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'error' => __('هیچ مورد معتبری برای اعمال انتخاب نشده است.', 'omniseller-hub')];
            }
        }
        $expected = [];
        if (!$dryRun && isset($options['expected']) && is_array($options['expected'])) {
            foreach ($options['expected'] as $keyText => $snapshot) {
                if (preg_match('/^(\d+):(\d+)$/D', (string) $keyText, $keyMatch) && is_array($snapshot)) {
                    $expected[(string) $keyText] = [
                        'old' => (float) ($snapshot['old'] ?? 0),
                        'sale' => (string) ($snapshot['sale'] ?? '')
                    ];
                }
            }
        }
        if ($expected) {
            // Reject a stale preview before creating a batch or mutating anything.
            foreach ($expected as $keyText => $snapshot) {
                [$expectedProductId, $expectedVariationId] = array_map('intval', explode(':', $keyText));
                $itemId = $expectedVariationId ?: $expectedProductId;
                wp_cache_delete($itemId, 'post_meta');
                $freshItem = wc_get_product($itemId);
                if (!$freshItem || abs((float) $freshItem->get_regular_price() - (float) $snapshot['old']) > 0.009) {
                    return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'stale' => true, 'error' => sprintf(__('قیمت محصول «%s» بعد از پیش‌نمایش تغییر کرده است؛ پیش‌نمایش کهنه است. دوباره پیش‌نمایش بگیر.', 'omniseller-hub'), $freshItem ? $freshItem->get_name() : $keyText)];
                }
                $freshSale = $freshItem->get_sale_price();
                $freshSaleText = $freshSale !== null ? (string) $freshSale : '';
                $snapshotSaleText = (string) $snapshot['sale'];
                $saleChanged = ($snapshotSaleText === '' && $freshSaleText !== '')
                    || ($snapshotSaleText !== '' && ($freshSaleText === '' || abs((float) $freshSaleText - (float) $snapshotSaleText) > 0.009));
                if ($saleChanged) {
                    return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'stale' => true, 'error' => sprintf(__('قیمت حراج محصول «%s» بعد از پیش‌نمایش تغییر کرده است؛ پیش‌نمایش کهنه است. دوباره پیش‌نمایش بگیر.', 'omniseller-hub'), $freshItem->get_name())];
                }
            }
        }

        // Stable ID ordering keeps preview pages and applied rows deterministic.
        $args = ['limit' => 100, 'page' => 1, 'return' => 'objects', 'status' => 'publish', 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC'];
        if ($categoryCheck['slugs']) {
            $args['category'] = $categoryCheck['slugs'];
        }
        if ($productIds) {
            $args['include'] = $productIds;
        } elseif ($productId) {
            $args['include'] = [$productId];
        }

        $rows = [];
        $batchId = '';
        $batchError = '';
        $queued = 0;
        $page = 1;
        $maxPages = max(1, (int) apply_filters('osh_price_max_pages', 1000));
        $previewLimit = max(1, (int) apply_filters('osh_price_preview_limit', 5000));
        $truncated = false;
        do {
            $args['page'] = $page;
            $result = wc_get_products($args);
            $pagePending = [];
            $pageProducts = is_object($result) && isset($result->products) ? (array) $result->products : [];
            $pageIds = array_map(static fn ($product) => (int) $product->get_id(), $pageProducts);
            $children = OSH_Utils::variationChildren($pageIds);
            $variationIds = [];
            foreach ($pageProducts as $product) {
                if ($product->is_type('variable')) {
                    foreach ($children[$product->get_id()] ?? [] as $variationId) {
                        $variationIds[] = $variationId;
                    }
                }
            }
            OSH_Utils::primeProductCaches($variationIds);
            foreach ($pageProducts as $product) {
                $targets = [];
                if ($product->is_type('variable')) {
                    $variationChildren = $children[$product->get_id()] ?? [];
                    foreach ($variationChildren as $variationId) {
                        $variation = wc_get_product($variationId);
                        if ($variation) {
                            $targets[] = [$variation, $product->get_id(), (int) $variationId, $product->get_name() . ' / ' . $variation->get_name()];
                        }
                    }
                } else {
                    $targets[] = [$product, $product->get_id(), 0, $product->get_name()];
                }

                foreach ($targets as [$item, $parentId, $variationId, $label]) {
                    $rowKey = (int) $parentId . ':' . (int) $variationId;
                    if ($selectedKeysProvided && !isset($selectedKeys[$rowKey])) {
                        continue;
                    }
                    $old = (float) $item->get_regular_price();
                    $sale = $item->get_sale_price();
                    $oldSale = $sale !== null ? (string) $sale : '';
                    $skip = '';
                    if ($old <= 0) {
                        $new = 0.0;
                        $skip = __('قیمت فعلی نامعتبر یا صفر است', 'omniseller-hub');
                    } else {
                        $new = $mode === 'set'
                            ? OSH_Pricing::target($amount, $round, $min, $max)
                            : OSH_Pricing::compute($old, $mode, $amount, $round, $min, $max);
                        if ($new <= 0) {
                            $skip = __('قیمت جدید نامعتبر یا صفر است', 'omniseller-hub');
                        } elseif ($sale !== '' && $sale !== null && (float) $sale > $new) {
                            $skip = __('قیمت حراج بالاتر از قیمت جدید است', 'omniseller-hub');
                        }
                    }
                    $changed = $skip === '' && abs($new - $old) >= 0.009;
                    if (count($rows) < $previewLimit) {
                        $delta = OSH_Pricing::deltaPercent($old, $new);
                        $rows[] = ['key' => $rowKey, 'id' => $parentId, 'variation_id' => $variationId, 'name' => $label, 'old' => $old, 'old_sale' => $oldSale, 'new' => $new, 'delta' => $delta, 'diff' => $new - $old, 'skip' => $skip, 'changed' => $changed];
                    } elseif (!$truncated) {
                        // One valid row beyond the preview cap is enough to prove
                        // truncation; a dry-run preview stops scanning the catalog here.
                        $truncated = true;
                        if ($dryRun) {
                            break 2;
                        }
                    }
                    if ($dryRun || !$changed) {
                        continue;
                    }
                    $pagePending[] = ['product_id' => $parentId, 'variation_id' => $variationId, 'new_price' => $new];
                }
            }
            if ($dryRun && $truncated) {
                break;
            }
            if (!$dryRun && $pagePending) {
                if ($batchId === '') {
                    $batchId = OSH_Batches::begin('price');
                    if ($batchId === '') {
                        $batchError = __('ثبت عملیات گروهی ناموفق بود.', 'omniseller-hub');
                        break;
                    }
                }
                $queued += OSH_Batches::append($batchId, $pagePending);
            }
            $totalPages = (int) ($result->max_num_pages ?? 1);
            $page++;
        } while ($page <= $totalPages && $page <= $maxPages);

        if ($dryRun) {
            return ['batchId' => '', 'rows' => $rows, 'applied' => false, 'queued' => 0, 'truncated' => $truncated];
        }
        if ($batchError !== '') {
            return ['batchId' => '', 'rows' => $rows, 'applied' => false, 'queued' => 0, 'error' => $batchError];
        }
        if ($batchId === '') {
            return ['batchId' => '', 'rows' => $rows, 'applied' => false, 'queued' => 0, 'error' => __('تغییری برای اعمال نبود.', 'omniseller-hub')];
        }
        $batchId = OSH_Batches::finish($batchId);
        if ($batchId === '') {
            return ['batchId' => '', 'rows' => $rows, 'applied' => false, 'queued' => 0, 'error' => __('تغییری برای اعمال نبود.', 'omniseller-hub')];
        }
        return ['batchId' => $batchId, 'rows' => $rows, 'applied' => false, 'queued' => $queued, 'truncated' => $truncated || $page > $maxPages];
    }

    /**
     * Validates one category ID or a list of category IDs: 0 means all.
     * Every supplied non-zero ID must be a real product_cat term.
     *
     * @param int|int[] $category
     * @return array{ok: bool, slug: string, slugs: string[], ids: int[], error: string}
     */
    public static function validatePriceCategory($category): array
    {
        $rawIds = is_array($category) ? $category : [$category];
        $ids = [];
        foreach ($rawIds as $rawId) {
            if (!is_scalar($rawId) || (int) $rawId < 0) {
                return ['ok' => false, 'slug' => '', 'slugs' => [], 'ids' => [], 'error' => __('دسته‌بندی انتخاب‌شده نامعتبر است.', 'omniseller-hub')];
            }
            $id = (int) $rawId;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return ['ok' => true, 'slug' => '', 'slugs' => [], 'ids' => [], 'error' => ''];
        }
        $slugs = [];
        foreach ($ids as $id) {
            $term = get_term($id, 'product_cat');
            if (!$term || is_wp_error($term) || $term->taxonomy !== 'product_cat') {
                return ['ok' => false, 'slug' => '', 'slugs' => [], 'ids' => [], 'error' => __('دسته‌بندی انتخاب‌شده وجود ندارد یا از نوع دسته محصول نیست.', 'omniseller-hub')];
            }
            $slugs[] = (string) $term->slug;
        }
        return ['ok' => true, 'slug' => $slugs[0], 'slugs' => $slugs, 'ids' => $ids, 'error' => ''];
    }

    /** Parses a scalar numeric input into a finite float, or returns null for invalid input. */
    public static function parseFiniteNumber($raw): ?float
    {
        if (!is_scalar($raw)) {
            return null;
        }
        if (is_float($raw) && !is_finite($raw)) {
            return null;
        }
        $text = trim((string) $raw);
        if ($text === '' || !is_numeric($text)) {
            return null;
        }
        $value = (float) $text;
        return is_finite($value) ? $value : null;
    }

    /** JSON payload for the live batch table (also unit-testable). */
    public static function batchStatusData(int $limit = 8): array
    {
        $batches = OSH_Batches::recent($limit);
        return [
            'batches' => array_map(static fn ($batch) => [
                'id' => $batch->id,
                'status' => $batch->status,
                'success' => (int) $batch->success,
                'failed' => (int) $batch->failed,
                'total' => (int) $batch->total,
                'progress' => (int) $batch->total > 0 ? (int) round((($batch->success + $batch->failed) / $batch->total) * 100) : 0
            ], $batches),
            'time' => current_time('mysql')
        ];
    }

    public static function ajaxBatchStatus(): void
    {
        check_ajax_referer('osh_batch_status', 'nonce');
        if (!current_user_can(OSH_Plugin::CAP)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست', 'omniseller-hub')], 403);
        }
        wp_send_json_success(self::batchStatusData());
    }

    public static function batchRetryHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_batch_retry');
        $id = OSH_Plugin::postText('batch_id');
        $result = OSH_Batches::retryFailed($id);
        OSH_Plugin::audit('batch_retry', 'batch', 0, ['batch' => $id, 'result' => $result]);
        OSH_Plugin::redirect('osh-pricing', empty($result['ok']) ? ($result['error'] ?? __('تلاش مجدد ناموفق بود.', 'omniseller-hub')) : sprintf(__('%d مورد برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub'), $result['retried']));
    }

    public static function batchAction(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_batch_action');
        $id = OSH_Plugin::postText('batch_id');
        $mode = OSH_Plugin::postKey('mode');
        if (!OSH_Batches::get($id)) {
            OSH_Plugin::redirect('osh-pricing', __('عملیات پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $message = '';
        if ($mode === 'pause') {
            OSH_Batches::pause($id);
            $message = __('عملیات متوقف شد.', 'omniseller-hub');
        } elseif ($mode === 'resume') {
            $result = OSH_Batches::resume($id);
            $message = empty($result['ok']) ? ($result['reason'] ?? __('ادامه ناموفق بود.', 'omniseller-hub')) : __('عملیات ادامه می‌یابد.', 'omniseller-hub');
        } elseif ($mode === 'cancel') {
            OSH_Batches::cancel($id);
            $message = __('عملیات لغو شد.', 'omniseller-hub');
        } elseif ($mode === 'undo') {
            $result = OSH_Plugin::undoPriceBatch($id);
            $message = sprintf(__('بازگردانی: %d برگشت، %d رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']);
        }
        OSH_Plugin::audit('batch_action', 'batch', 0, ['batch' => $id, 'mode' => $mode]);
        OSH_Plugin::redirect('osh-pricing', $message);
    }

    public static function saveChannelRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_channel_rule');
        global $wpdb;
        $channel = OSH_Plugin::postKey('channel');
        if (!in_array($channel, ['telegram', 'bale'], true)) {
            OSH_Plugin::redirect('osh-pricing', __('قاعدهٔ قیمت کانال فقط برای تلگرام یا بله است؛ برای قیمت سایت از قیمت‌گذاری گروهی یا کمپین استفاده کنید.', 'omniseller-hub'), 'error');
        }
        $modeRaw = OSH_Plugin::postInput('mode');
        $mode = in_array($modeRaw, ['percent', 'fixed', 'set'], true) ? $modeRaw : 'percent';
        $amountValue = OSH_Plugin::postFiniteNumber('amount');
        if ($amountValue === null) {
            OSH_Plugin::redirect('osh-pricing', __('مقدار قاعده کانال نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $amount = $mode === 'percent' ? max(-95, min(500, $amountValue)) : max(-1.0e12, min(1.0e12, $amountValue));
        $categoryId = OSH_Plugin::postInt('category', 0);
        if ($categoryId > 0) {
            $categoryCheck = self::validatePriceCategory($categoryId);
            if (!$categoryCheck['ok']) {
                OSH_Plugin::redirect('osh-pricing', $categoryCheck['error'], 'error');
            }
        } elseif ($categoryId < 0) {
            OSH_Plugin::redirect('osh-pricing', __('دسته‌بندی انتخاب‌شده نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $productId = max(0, OSH_Plugin::postInt('product', 0));
        if ($productId > 0 && (!function_exists('wc_get_product') || !wc_get_product($productId))) {
            OSH_Plugin::redirect('osh-pricing', __('محصول انتخاب‌شده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $inserted = $wpdb->insert(OSH_Plugin::table('price_rules'), [
            'channel_key' => $channel,
            'category_id' => $categoryId,
            'product_id' => $productId,
            'priority' => max(0, min(1000, OSH_Plugin::postInt('priority', 10))),
            'mode' => $mode,
            'amount' => $amount,
            'round_to' => max(1, min(1_000_000, OSH_Plugin::postInt('round', 1000))),
            'active' => 1,
            'created_at' => current_time('mysql')
        ]);
        if (!$inserted || (int) $wpdb->insert_id <= 0) {
            OSH_Plugin::redirect('osh-pricing', __('ثبت قاعده کانال ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit('channel_rule_saved', 'price_rule', (int) $wpdb->insert_id, ['channel' => $channel, 'mode' => $mode, 'amount' => $amount]);
        OSH_Plugin::redirect('osh-pricing', __('قاعده کانال ذخیره شد.', 'omniseller-hub'));
    }

    public static function deleteChannelRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_channel_rule');
        global $wpdb;
        $id = OSH_Plugin::postInt('rule_id', 0);
        if ($id <= 0) {
            OSH_Plugin::redirect('osh-pricing', __('قاعده کانال پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $deleted = $wpdb->delete(OSH_Plugin::table('price_rules'), ['id' => $id], ['%d']);
        if ($deleted !== 1) {
            OSH_Plugin::redirect('osh-pricing', __('قاعده کانال پیدا نشد یا قبلاً حذف شده است.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit('channel_rule_deleted', 'price_rule', $id);
        OSH_Plugin::redirect('osh-pricing', __('قاعده حذف شد.', 'omniseller-hub'));
    }

    public static function previewChannelRulesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_preview_channel_rules');
        $result = self::applyChannelRules(true, 12);
        set_transient('osh_channel_preview_' . get_current_user_id(), $result['rows'], 10 * MINUTE_IN_SECONDS);
        OSH_Plugin::redirect('osh-pricing', sprintf(__('پیش‌نمایش %d ردیف کانال آماده است.', 'omniseller-hub'), count($result['rows'])));
    }

    public static function applyChannelRulesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_apply_channel_rules');
        $result = self::applyChannelRules();
        if (isset($result['error'])) {
            OSH_Plugin::redirect('osh-pricing', (string) $result['error'], 'error');
        }
        if (empty($result['complete'])) {
            OSH_Plugin::redirect('osh-pricing', sprintf(__('قسمتی از اعمال قواعد انجام شد و ادامه در پس‌زمینه با شناسه %s ادامه می‌یابد.', 'omniseller-hub'), (string) ($result['task'] ?? '')), 'error');
        }
        $message = sprintf(__('%d قیمت کانال از %d قاعده به‌روزرسانی شد.', 'omniseller-hub'), $result['updated'], $result['rules']);
        if (!empty($result['released'])) {
            $message .= ' ' . sprintf(__('%d قیمت کانال بدون قاعدهٔ فعال آزاد شد و %d محصول برای همگام‌سازی صف شد.', 'omniseller-hub'), (int) $result['released'], (int) ($result['synced_products'] ?? 0));
        }
        OSH_Plugin::redirect('osh-pricing', $message, 'success');
    }

    public static function undoPricing(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_undo_pricing');
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-pricing', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $batchId = (string) get_option('osh_last_batch_id', '');
        if ($batchId === '') {
            OSH_Plugin::redirect('osh-pricing', __('عملیاتی برای بازگردانی وجود ندارد.', 'omniseller-hub'), 'error');
        }
        $batch = OSH_Batches::get($batchId);
        if ($batch && $batch->status === 'running') {
            OSH_Plugin::redirect('osh-pricing', __('عملیات در حال اجراست؛ پس از پایان دوباره تلاش کنید.', 'omniseller-hub'), 'error');
        }
        if ($batch && in_array($batch->status, ['pending', 'paused'], true)) {
            OSH_Batches::cancel($batchId);
        }
        $result = self::undoPriceBatch($batchId);
        delete_option('osh_last_batch_id');
        OSH_Plugin::audit('pricing_undone', 'product_batch', 0, $result);
        OSH_Plugin::redirect('osh-pricing', sprintf(__('بازگردانی: %d مورد برگشت، %d مورد رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']));
    }

    /**
     * Restores a batch only when the current price still equals the batch's
     * new price, so newer manual changes are never destroyed.
     *
     * @return array{batch: string, restored: int, skipped: int, total: int}
     */
    public static function undoPriceBatch(string $batchId): array
    {
        $taskId = OSH_Tasks::enqueue('undo_price', ['batch_id' => $batchId], 0);
        if ($taskId === '') {
            return ['batch' => $batchId, 'restored' => 0, 'skipped' => 0, 'total' => 0, 'error' => __('ثبت کار بازگردانی ناموفق بود.', 'omniseller-hub')];
        }
        OSH_Tasks::drain($taskId, 10000, 100);
        $task = OSH_Tasks::get($taskId);
        $state = $task ? (json_decode((string) $task->payload, true) ?: []) : [];
        return [
            'batch' => $batchId,
            'restored' => (int) ($state['restored'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
        ];
    }

    public static function adjustInventory(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_adjust_inventory');
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-inventory', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $productId = OSH_Plugin::postInt('product_id', 0);
        $variationId = OSH_Plugin::postInt('variation_id', 0);
        $warehouse = OSH_Plugin::postKey('warehouse', '');
        $delta = OSH_Plugin::postInt('delta', 0);
        $reason = OSH_Plugin::postText('reason');
        $product = $productId ? wc_get_product($productId) : null;
        if (!$product) {
            OSH_Plugin::redirect('osh-inventory', __('محصول نامعتبر است.', 'omniseller-hub'), 'error');
        }
        if ($variationId > 0) {
            $variationProduct = wc_get_product($variationId);
            if (!$variationProduct || !$variationProduct->is_type('variation') || (int) $variationProduct->get_parent_id() !== $productId) {
                OSH_Plugin::redirect('osh-inventory', __('تنوع انتخاب‌شده متعلق به این محصول نیست.', 'omniseller-hub'), 'error');
            }
        } elseif ($product->is_type('variation')) {
            OSH_Plugin::redirect('osh-inventory', __('محصول انتخاب‌شده تنوع است؛ ابتدا محصول اصلی را انتخاب کنید.', 'omniseller-hub'), 'error');
        }
        if ($delta === 0) {
            OSH_Plugin::redirect('osh-inventory', __('مقدار تغییر صفر است.', 'omniseller-hub'), 'error');
        }
        if ($warehouse !== '' && $warehouse !== OSH_Inventory::PRIMARY_WAREHOUSE) {
            OSH_Plugin::redirect('osh-inventory', __('فقط موجودی مرکزی پشتیبانی می‌شود؛ ووکامرس مرجع موجودی است.', 'omniseller-hub'), 'error');
        }
        $result = OSH_Inventory::adjustWooStock($productId, $variationId, $delta, $reason);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-inventory', $result['error'] ?? __('تعدیل ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit('inventory_adjusted', 'product', $productId, ['variation' => $variationId, 'warehouse' => OSH_Inventory::PRIMARY_WAREHOUSE, 'delta' => $delta, 'old' => $result['old'], 'new' => $result['new'], 'reason' => $reason]);
        OSH_Plugin::redirect('osh-inventory', sprintf(__('موجودی مرکزی: %d → %d', 'omniseller-hub'), $result['old'], $result['new']));
    }

    public static function syncInventory(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_inventory');
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-inventory', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $result = OSH_Inventory::syncAll();
        OSH_Plugin::audit('inventory_synced', 'inventory', 0, $result);
        $message = sprintf(__('موجودی %d محصول در %d صفحه بررسی شد؛ %d ردیف مطابق ووکامرس شد (رزروها حفظ شدند).', 'omniseller-hub'), $result['products'], $result['pages'], $result['rows']);
        if ($result['errors']) {
            OSH_Plugin::redirect('osh-inventory', $message . sprintf(__(' %d مورد ناموفق بود؛ جزئیات در تاریخچه عملیات ثبت شد.', 'omniseller-hub'), $result['errors']), 'error');
        }
        OSH_Plugin::redirect('osh-inventory', $message);
    }

    /**
     * Recomputes channel prices with predictable rule precedence:
     * product rule > category rule > general rule, then priority desc, then id desc.
     * Variations are priced independently from their parent.
     */
    public static function applyChannelRules(bool $dryRun = false, int $limit = 0): array
    {
        global $wpdb;
        if (!OSH_Plugin::wooActive()) {
            return ['rules' => 0, 'updated' => 0, 'rows' => [], 'error' => __('ووکامرس فعال نیست', 'omniseller-hub')];
        }
        $ruleCount = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('price_rules') . ' WHERE active = 1');
        $batchId = 'ch_' . gmdate('YmdHis') . '_' . wp_generate_password(4, false);
        // Product loads are keyset-paged in bounded chunks; catalog APIs keep 'paginate' => true.
        if ($dryRun) {
            $rows = [];
            $skipped = 0;
            $products = 0;
            $cursor = 0;
            $payload = ['batch_id' => $batchId, 'dry_run' => true, 'updated' => 0, 'skipped' => 0, 'products' => 0];
            $previewLimit = max(1, (int) apply_filters('osh_channel_preview_limit', 1000));
            $maxPages = max(1, (int) apply_filters('osh_channel_max_pages', 1000));
            $pages = 0;
            do {
                $chunk = OSH_Queue::taskChannelRules($payload, $cursor, 100);
                $pages++;
                $rows = array_merge($rows, (array) ($chunk['delta']['rows'] ?? []));
                $skipped += (int) ($chunk['delta']['skipped'] ?? 0);
                $products += (int) ($chunk['delta']['products'] ?? 0);
                $cursor = (int) ($chunk['cursor'] ?? 0);
                $payload['skipped'] = $skipped;
                $payload['products'] = $products;
                if ($limit > 0 && count($rows) >= $limit) {
                    $rows = array_slice($rows, 0, $limit);
                    break;
                }
            } while (empty($chunk['done']) && count($rows) < $previewLimit && $pages < $maxPages);
            if (count($rows) >= $previewLimit) {
                $rows = array_slice($rows, 0, $previewLimit);
            }
            return ['rules' => $ruleCount, 'updated' => 0, 'skipped' => $skipped, 'rows' => $rows, 'batchId' => $batchId];
        }
        $payload = ['batch_id' => $batchId, 'dry_run' => false, 'updated' => 0, 'skipped' => 0, 'products' => 0];
        if ($limit > 0) {
            $payload['max_products'] = $limit;
        }
        $taskId = OSH_Tasks::enqueue('channel_rules', $payload, 0);
        if ($taskId === '') {
            return ['rules' => $ruleCount, 'updated' => 0, 'skipped' => 0, 'rows' => [], 'batchId' => $batchId, 'error' => __('ثبت کار پس‌زمینه ناموفق بود.', 'omniseller-hub')];
        }
        $drain = OSH_Tasks::drain($taskId, 10000, 100);
        $task = OSH_Tasks::get($taskId);
        $state = $task ? (json_decode((string) $task->payload, true) ?: []) : [];
        $released = ['released' => 0, 'products' => 0];
        $complete = $task && (string) $task->status === 'done';
        if ($complete) {
            $released = self::releaseStaleRulePrices();
        }
        return [
            'rules' => $ruleCount,
            'updated' => (int) ($state['updated'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'released' => (int) ($released['released'] ?? 0),
            'synced_products' => (int) ($released['products'] ?? 0),
            'complete' => $complete,
            'task' => $taskId,
            'rows' => [],
            'batchId' => $batchId,
        ];
    }

    /**
     * Releases rule-owned channel prices that no longer match an active rule,
     * restoring the pre-rule price from rule history when available and queueing
     * channel sync for affected published products. Campaign-owned rows are
     * never touched.
     *
     * @return array{released:int, products:int}
     */
    public static function releaseStaleRulePrices(): array
    {
        global $wpdb;
        $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('price_rules') . ' WHERE active = 1 ORDER BY priority DESC, id DESC') ?: [];
        $pricesTable = OSH_Plugin::table('channel_prices');
        $historyTable = OSH_Plugin::table('price_history');
        $released = 0;
        $affected = [];
        $cursor = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$pricesTable} WHERE owner_type = 'rule' AND id > %d ORDER BY id ASC LIMIT 100",
                $cursor
            )) ?: [];
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $cursor = max($cursor, (int) $row->id);
                $productId = (int) $row->product_id;
                $variationId = (int) $row->variation_id;
                $channel = (string) $row->channel_key;
                $product = wc_get_product($productId);
                if (!$product) {
                    $wpdb->delete($pricesTable, ['id' => (int) $row->id], ['%d']);
                    $released++;
                    continue;
                }
                $categoryIds = wp_get_post_terms($productId, 'product_cat', ['fields' => 'ids']);
                $winner = self::winningRule($rules, $channel, $productId, is_array($categoryIds) ? $categoryIds : []);
                $item = $variationId ? wc_get_product($variationId) : $product;
                $base = $item ? (float) $item->get_regular_price() : 0.0;
                $expected = ($winner && $base > 0) ? OSH_Pricing::compute($base, (string) $winner->mode, (float) $winner->amount, (int) $winner->round_to) : 0.0;
                $matches = $winner && $expected > 0 && (int) $row->owner_id === (int) $winner->id && abs((float) $row->price - $expected) < 0.009;
                if ($matches) {
                    continue;
                }
                $restore = 0.0;
                $lookup = (float) $row->price;
                for ($depth = 0; $depth < 10; $depth++) {
                    $hist = $wpdb->get_row($wpdb->prepare(
                        "SELECT id, old_price FROM {$historyTable} WHERE channel_key = %s AND product_id = %d AND variation_id = %d AND abs(new_price - %f) < 0.009 AND status = 'applied' AND batch_id LIKE %s ORDER BY id DESC LIMIT 1",
                        $channel,
                        $productId,
                        $variationId,
                        $lookup,
                        $wpdb->esc_like('ch_') . '%'
                    ));
                    if (!$hist) {
                        break;
                    }
                    $old = (float) $hist->old_price;
                    if ($old <= 0) {
                        $restore = 0.0;
                        break;
                    }
                    $older = $wpdb->get_row($wpdb->prepare(
                        "SELECT id FROM {$historyTable} WHERE channel_key = %s AND product_id = %d AND variation_id = %d AND abs(new_price - %f) < 0.009 AND status = 'applied' AND batch_id LIKE %s ORDER BY id DESC LIMIT 1",
                        $channel,
                        $productId,
                        $variationId,
                        $old,
                        $wpdb->esc_like('ch_') . '%'
                    ));
                    $restore = $old;
                    if (!$older) {
                        break;
                    }
                    $lookup = $old;
                }
                if ($restore > 0) {
                    $wpdb->replace($pricesTable, [
                        'product_id' => $productId,
                        'variation_id' => $variationId,
                        'channel_key' => $channel,
                        'price' => $restore,
                        'rule_id' => 0,
                        'owner_type' => 'manual',
                        'owner_id' => 0,
                        'updated_at' => current_time('mysql'),
                    ]);
                } else {
                    $wpdb->delete($pricesTable, ['id' => (int) $row->id], ['%d']);
                }
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$historyTable} SET status = 'undone' WHERE channel_key = %s AND product_id = %d AND variation_id = %d AND status = 'applied' AND batch_id LIKE %s",
                    $channel,
                    $productId,
                    $variationId,
                    $wpdb->esc_like('ch_') . '%'
                ));
                $released++;
                $affected[$productId] = true;
            }
        } while (count($rows) === 100);
        foreach (array_keys($affected) as $productId) {
            OSH_Queue::queueChannelSync((int) $productId);
        }
        return ['released' => $released, 'products' => count($affected)];
    }

    /** Highest specificity rule that matches a channel, product and its categories. */
    public static function winningRule(array $rules, string $channel, int $productId, array $categoryIds): ?object
    {
        $matched = [];
        foreach ($rules as $rule) {
            if ($rule->channel_key !== $channel) {
                continue;
            }
            if ((int) $rule->category_id && !in_array((int) $rule->category_id, array_map('intval', $categoryIds), true)) {
                continue;
            }
            if ((int) $rule->product_id && (int) $rule->product_id !== $productId) {
                continue;
            }
            $matched[] = $rule;
        }
        $winner = OSH_Pricing::bestRule(array_map(static fn ($rule) => [
            'id' => (int) $rule->id,
            'product_id' => (int) $rule->product_id,
            'category_id' => (int) $rule->category_id,
            'priority' => (int) $rule->priority,
        ], $matched));
        return $winner === null ? null : $matched[$winner];
    }

    public static function channelPrice(int $productId, string $channel, int $variationId = 0): ?float
    {
        $row = self::channelPriceRow($productId, $channel, $variationId);
        return $row === null ? null : (float) $row->price;
    }

    /** Full channel price row, including explicit ownership state. */
    public static function channelPriceRow(int $productId, string $channel, int $variationId = 0): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('channel_prices') . ' WHERE product_id = %d AND variation_id = %d AND channel_key = %s',
            $productId,
            $variationId,
            $channel
        )) ?: null;
    }

    /**
     * One-time legacy backfill for channel price ownership.
     * Explicit ownership wins; only blank legacy rows are classified.
     * Running campaign rows are matched from applied campaign history once,
     * remaining rule_id rows become rule-owned, and the rest manual.
     *
     * @return array{campaign:int,rule:int,manual:int}
     */
    public static function backfillChannelOwners(): array
    {
        global $wpdb;
        $prices = OSH_Plugin::table('channel_prices');
        $history = OSH_Plugin::table('price_history');
        $campaigns = OSH_Plugin::table('campaigns');
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $campaign = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$prices} cp
             INNER JOIN (
                SELECT h.product_id, h.variation_id, h.channel_key, h.rule_id, MAX(h.id) AS max_id
                FROM {$history} h
                INNER JOIN {$campaigns} c ON c.id = h.rule_id
                WHERE h.status = 'applied' AND h.batch_id LIKE %s AND c.status IN ('ACTIVE','running')
                GROUP BY h.product_id, h.variation_id, h.channel_key, h.rule_id
             ) latest ON latest.product_id = cp.product_id AND latest.variation_id = cp.variation_id AND latest.channel_key = cp.channel_key
             INNER JOIN {$history} h2 ON h2.id = latest.max_id
             SET cp.owner_type = 'campaign', cp.owner_id = cp.rule_id
             WHERE cp.owner_type = '' AND cp.rule_id > 0 AND cp.rule_id = latest.rule_id
               AND ABS(cp.price - h2.new_price) < 0.009",
            $cmpLike
        ));
        $rules = OSH_Plugin::table('price_rules');
        $rule = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$prices} cp SET cp.owner_type = 'rule', cp.owner_id = cp.rule_id
             WHERE cp.owner_type = '' AND cp.rule_id > 0
               AND EXISTS (SELECT 1 FROM {$rules} r WHERE r.id = cp.rule_id AND r.channel_key = cp.channel_key)
               AND NOT EXISTS (
                   SELECT 1 FROM {$history} h
                   WHERE h.rule_id = cp.rule_id AND h.product_id = cp.product_id
                     AND h.variation_id = cp.variation_id AND h.channel_key = cp.channel_key
                     AND h.batch_id LIKE %s
               )",
            $cmpLike
        ));
        // Remaining rows have no explicit owner: stale campaign references and
        // deleted rules become manual so they are never mistaken for rule state.
        $manual = (int) $wpdb->query(
            "UPDATE {$prices} SET owner_type = 'manual', owner_id = 0, rule_id = 0 WHERE owner_type = ''"
        );
        return ['campaign' => $campaign, 'rule' => $rule, 'manual' => $manual];
    }

    /**
     * Current active channel rule price for a product/variation, used when a
     * campaign releases ownership and the price must be recalculated, not
     * restored to a possibly stale pre-campaign number.
     *
     * @return array{price:float,rule_id:int}|null
     */
    public static function channelRulePrice(int $productId, int $variationId, string $channel): ?array
    {
        global $wpdb;
        $rules = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('price_rules') . ' WHERE active = 1 AND channel_key = %s ORDER BY priority DESC, id DESC',
            $channel
        ));
        if (!$rules) {
            return null;
        }
        $item = wc_get_product($variationId ?: $productId);
        if (!$item) {
            return null;
        }
        $base = (float) $item->get_regular_price();
        if ($base <= 0) {
            return null;
        }
        $categoryIds = wp_get_post_terms($productId, 'product_cat', ['fields' => 'ids']);
        if (is_wp_error($categoryIds)) {
            $categoryIds = [];
        }
        $winner = self::winningRule($rules, $channel, $productId, $categoryIds);
        if (!$winner) {
            return null;
        }
        $price = OSH_Pricing::compute($base, $winner->mode, (float) $winner->amount, (int) $winner->round_to);
        if ($price <= 0) {
            return null;
        }
        return ['price' => $price, 'rule_id' => (int) $winner->id];
    }

    /** Rendered publication text for a product using the configured template. */
    public static function channelCaption($product, string $channel, int $templateId = 0, string $override = ''): string
    {
        if (!$product instanceof WC_Product) {
            return '';
        }
        $render = OSH_Templates::renderForProduct($product, $channel, $templateId, $override);
        return (string) ($render['text'] ?? '');
    }

    /** Backward-compatible Telegram caption. */
    public static function telegramCaption($product): string
    {
        return self::channelCaption($product, 'telegram');
    }

    /**
     * Effective publish price for a channel with an explicit source label.
     * Default follows the WooCommerce effective (sale-aware) price; an explicit
     * channel price row (manual/rule/campaign) overrides it. Variable products
     * use all variation channel rows when present, otherwise the site range.
     * A partial channel-price set is reported as invalid instead of mixing
     * channel and site prices silently.
     *
     * @return array{ok:bool, min:float, max:float, price:float, regular:?float, source:string, owner_type:string, owner_id:int, label:string, formatted:string, reason:string}
     */
    public static function effectivePriceInfo($product, string $channel): array
    {
        global $wpdb;
        $missing = static fn (string $reason): array => [
            'ok' => false, 'min' => 0.0, 'max' => 0.0, 'price' => 0.0, 'regular' => null,
            'source' => 'missing', 'owner_type' => '', 'owner_id' => 0,
            'label' => OSH_Pricing::sourceLabel('missing'), 'formatted' => __('قیمت معتبر تنظیم نشده', 'omniseller-hub'),
            'reason' => $reason,
        ];
        if (!$product instanceof WC_Product) {
            return $missing(__('محصول موجود نیست', 'omniseller-hub'));
        }
        $format = static fn ($value) => html_entity_decode(wp_strip_all_tags(wc_price((float) $value)), ENT_QUOTES, 'UTF-8');
        $min = 0.0;
        $max = 0.0;
        $regular = null;
        $source = 'site';
        $ownerType = '';
        $ownerId = 0;
        if ($product->is_type('variable')) {
            $children = array_map('intval', $product->get_children());
            if (!$children) {
                return $missing(__('محصول متغیر تنوع فعال ندارد', 'omniseller-hub'));
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT variation_id, price, owner_type, owner_id FROM ' . OSH_Plugin::table('channel_prices') . ' WHERE product_id = %d AND variation_id > 0 AND channel_key = %s',
                $product->get_id(),
                $channel
            )) ?: [];
            // A zero/negative row is ignored, matching simple product behavior;
            // only positive variation prices count as explicit channel prices.
            $childSet = array_fill_keys($children, true);
            $byVariation = [];
            foreach ($rows as $row) {
                $variationId = (int) $row->variation_id;
                if (isset($childSet[$variationId]) && (float) $row->price > 0) {
                    $byVariation[$variationId] = $row;
                }
            }
            if ($byVariation) {
                $channelPrices = [];
                $owners = [];
                $regulars = [];
                foreach ($children as $variationId) {
                    if (!isset($byVariation[$variationId])) {
                        return $missing(__('قیمت اختصاصی کانال برای همه تنوع‌های محصول تنظیم نشده است', 'omniseller-hub'));
                    }
                    $price = (float) $byVariation[$variationId]->price;
                    if ($price <= 0) {
                        return $missing(__('قیمت یکی از تنوع‌های کانال نامعتبر است', 'omniseller-hub'));
                    }
                    $channelPrices[] = $price;
                    $owners[] = (string) $byVariation[$variationId]->owner_type;
                    $regulars[] = self::channelHistoryRegular((int) $product->get_id(), $variationId, $channel, $price);
                }
                $min = (float) min($channelPrices);
                $max = (float) max($channelPrices);
                $uniqueOwners = array_values(array_unique($owners));
                $firstOwner = $uniqueOwners[0] ?? 'manual';
                if (count($uniqueOwners) === 1 && $firstOwner === 'campaign') {
                    $source = 'campaign';
                    $ownerType = 'campaign';
                    $ownerId = (int) ($byVariation[$children[0]]->owner_id ?? 0);
                } elseif (count($uniqueOwners) === 1 && $firstOwner === 'rule') {
                    $source = 'rule';
                    $ownerType = 'rule';
                    $ownerId = (int) ($byVariation[$children[0]]->owner_id ?? 0);
                } else {
                    $source = 'channel';
                    $ownerType = $firstOwner !== '' ? $firstOwner : 'manual';
                }
                $regular = self::uniformRegular($min, $max, $regulars);
            } else {
                $sitePrices = [];
                $regulars = [];
                foreach ($children as $variationId) {
                    $variation = wc_get_product($variationId);
                    if (!$variation) {
                        return $missing(__('تنوع محصول پیدا نشد', 'omniseller-hub'));
                    }
                    $price = (float) $variation->get_price();
                    if ($price <= 0) {
                        return $missing(__('قیمت مؤثر سایت برای همه تنوع‌ها معتبر نیست', 'omniseller-hub'));
                    }
                    $sitePrices[] = $price;
                    $variationRegular = (float) $variation->get_regular_price();
                    $regulars[] = $variationRegular > $price ? $variationRegular : null;
                }
                $min = (float) min($sitePrices);
                $max = (float) max($sitePrices);
                $source = 'site';
                $regular = self::uniformRegular($min, $max, $regulars);
            }
        } else {
            $lookupProductId = (int) $product->get_id();
            $lookupVariationId = 0;
            if ($product->is_type('variation') && (int) $product->get_parent_id() > 0) {
                $lookupProductId = (int) $product->get_parent_id();
                $lookupVariationId = (int) $product->get_id();
            }
            $row = self::channelPriceRow($lookupProductId, $channel, $lookupVariationId);
            if ($row && (float) $row->price > 0) {
                $min = $max = (float) $row->price;
                $ownerType = (string) $row->owner_type;
                $ownerId = (int) $row->owner_id;
                if ($ownerType === 'campaign') {
                    $source = 'campaign';
                } elseif ($ownerType === 'rule') {
                    $source = 'rule';
                } else {
                    $source = 'channel';
                    $ownerType = $ownerType !== '' ? $ownerType : 'manual';
                }
                // Never compare a channel-specific price with the site regular price:
                // use the channel's own applied history if it matches the current price.
                $regular = self::channelHistoryRegular($lookupProductId, $lookupVariationId, $channel, $min);
            } else {
                $site = (float) $product->get_price();
                if ($site <= 0) {
                    return $missing(__('قیمت مؤثر سایت تنظیم نشده است', 'omniseller-hub'));
                }
                $min = $max = $site;
                $source = 'site';
                $baseRegular = (float) $product->get_regular_price();
                $regular = $baseRegular > $min ? $baseRegular : null;
            }
        }
        $formatted = $min === $max ? $format($min) : $format($min) . __(' تا ', 'omniseller-hub') . $format($max);
        return [
            'ok' => true, 'min' => $min, 'max' => $max, 'price' => $min, 'regular' => $regular,
            'source' => $source, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'label' => OSH_Pricing::sourceLabel($source), 'formatted' => $formatted, 'reason' => '',
        ];
    }

    /** Previous channel price from applied history only when it matches the current channel price. */
    private static function channelHistoryRegular(int $productId, int $variationId, string $channel, float $current): ?float
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT old_price, new_price FROM ' . OSH_Plugin::table('price_history') . " WHERE channel_key = %s AND product_id = %d AND variation_id = %d AND status = 'applied' AND new_price > 0 ORDER BY id DESC LIMIT 1",
            $channel,
            $productId,
            $variationId
        ));
        if ($row && abs((float) $row->new_price - $current) <= 0.009 && (float) $row->old_price > $current) {
            return (float) $row->old_price;
        }
        return null;
    }

    /**
     * A single regular price is only safe when the published price is uniform
     * and every variation shares the same reference price; otherwise no
     * discount is fabricated for a mixed range.
     *
     * @param array<int, ?float> $regulars
     */
    private static function uniformRegular(float $min, float $max, array $regulars): ?float
    {
        if (abs($max - $min) > 0.009 || !$regulars) {
            return null;
        }
        $first = $regulars[0];
        if ($first === null || $first <= $min) {
            return null;
        }
        foreach ($regulars as $regular) {
            if ($regular === null || abs($regular - $first) > 0.009) {
                return null;
            }
        }
        return $first;
    }

    /** Final publish price text; follows the site effective price unless an explicit channel price exists. */
    public static function channelPriceText($product, string $channel): string
    {
        $info = self::effectivePriceInfo($product, $channel);
        if (empty($info['ok'])) {
            return __('قیمت معتبر تنظیم نشده', 'omniseller-hub');
        }
        return (string) $info['formatted'];
    }

    /** Restores one channel-price batch, never overwriting newer changes. */
    public static function undoChannelBatch(string $batchId): array
    {
        $taskId = OSH_Tasks::enqueue('undo_channel', ['batch_id' => $batchId], 0);
        if ($taskId === '') {
            return ['batch' => $batchId, 'restored' => 0, 'skipped' => 0, 'total' => 0, 'error' => __('ثبت کار بازگردانی ناموفق بود.', 'omniseller-hub')];
        }
        OSH_Tasks::drain($taskId, 10000, 100);
        $task = OSH_Tasks::get($taskId);
        $state = $task ? (json_decode((string) $task->payload, true) ?: []) : [];
        return [
            'batch' => $batchId,
            'restored' => (int) ($state['restored'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
        ];
    }

    public static function undoChannelPricesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_undo_channel_prices');
        $batchId = (string) get_option('osh_last_channel_batch_id', '');
        if ($batchId === '') {
            OSH_Plugin::redirect('osh-pricing', __('تغییر قیمت کانالی برای بازگردانی وجود ندارد.', 'omniseller-hub'), 'error');
        }
        $result = self::undoChannelBatch($batchId);
        delete_option('osh_last_channel_batch_id');
        OSH_Plugin::audit('channel_prices_undone', 'channel_price', 0, $result);
        OSH_Plugin::redirect('osh-pricing', sprintf(__('بازگردانی کانال: %d مورد برگشت، %d مورد رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']));
    }
}
