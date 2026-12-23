<?php
/**
 * Admin campaign UI/handlers, campaign lifecycle scheduling/catch-up and storefront campaign display.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Admin_Campaigns
{
    public static function pageCampaigns(): void
    {
        OSH_Admin_UI::shell(__('کمپین‌های تخفیف', 'omniseller-hub'), __('ساخت، زمان‌بندی و مدیریت تخفیف‌های نام‌دار', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
            $categories = is_array($categories) ? $categories : [];
            $editId = OSH_Plugin::getInt('campaign_id', 0);
            $editing = $editId ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $editId)) : null;
            $editingCategories = $editing ? OSH_Campaigns::categoryIds($editing) : [];
            $editingProducts = $editing ? array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT product_id FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d', $editing->id))) : [];
            $editingChannels = $editing ? array_map('trim', explode(',', (string) $editing->channels)) : ['woocommerce'];
            $editingVariations = $editing ? array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT variation_id FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d AND variation_id > 0', $editing->id))) : [];
            $products = OSH_Admin_Products::pickerProducts($editingProducts);
            $campaignPage = max(1, OSH_Plugin::getInt('campaign_page', 1));
            $campaignPageSize = max(1, min(200, (int) apply_filters('osh_campaign_list_page_size', 50)));
            $campaignTotal = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('campaigns'));
            $campaignPages = max(1, (int) ceil($campaignTotal / $campaignPageSize));
            $campaignPage = min($campaignPage, $campaignPages);
            $campaigns = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' ORDER BY id DESC LIMIT %d OFFSET %d',
                $campaignPageSize,
                ($campaignPage - 1) * $campaignPageSize
            )) ?: [];
            $activeCampaigns = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('campaigns') . " WHERE status IN ('ACTIVE','SCHEDULED','running','scheduled') ORDER BY id DESC LIMIT 500") ?: [];
            $calendarCampaigns = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . OSH_Plugin::table('campaigns') . " WHERE status NOT IN ('CANCELLED','cancelled') AND end_at >= %s ORDER BY start_at ASC LIMIT 200",
                wp_date('Y-m-d 00:00:00')
            )) ?: [];
            $channels = $wpdb->get_results('SELECT channel_key, label FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
            $preview = get_transient('osh_campaign_preview_' . get_current_user_id());
            if (is_array($preview) && isset($preview['campaign']) && (int) ($preview['campaign']->id ?? 0) > 0) {
                $previewId = (int) $preview['campaign']->id;
                $previewStillValid = !empty($preview['in_memory'])
                    ? (isset($preview['base_fingerprint']) && hash_equals(self::previewFingerprint($previewId), (string) $preview['base_fingerprint']))
                    : hash_equals(self::previewFingerprint($previewId), (string) ($preview['token'] ?? ''));
                if (!$previewStillValid) {
                    delete_transient('osh_campaign_preview_' . get_current_user_id());
                    $preview = false;
                }
            }
            $availableVariations = [];
            foreach ($products as $campaignProduct) {
                if (!$campaignProduct->is_type('variable')) {
                    continue;
                }
                foreach ($campaignProduct->get_children() as $variationId) {
                    $variation = wc_get_product($variationId);
                    if ($variation) {
                        $availableVariations[] = ['pair' => $campaignProduct->get_id() . ':' . $variationId, 'label' => $campaignProduct->get_name() . ' / ' . $variation->get_name()];
                    }
                }
            }
            $counts = [];
            $displayedCampaignIds = array_map(static fn ($row) => (int) $row->id, $campaigns);
            if ($displayedCampaignIds) {
                $countPlaceholders = implode(',', array_fill(0, count($displayedCampaignIds), '%d'));
                foreach ($wpdb->get_results($wpdb->prepare(
                    'SELECT campaign_id, COUNT(*) n FROM ' . OSH_Plugin::table('campaign_products') . " WHERE campaign_id IN ({$countPlaceholders}) GROUP BY campaign_id",
                    ...$displayedCampaignIds
                )) as $row) {
                    $counts[(int) $row->campaign_id] = (int) $row->n;
                }
            }
            $statusLabels = [
                'DRAFT' => __('پیش‌نویس', 'omniseller-hub'),
                'SCHEDULED' => __('زمان‌بندی‌شده', 'omniseller-hub'),
                'ACTIVE' => __('فعال', 'omniseller-hub'),
                'COMPLETED' => __('پایان‌یافته', 'omniseller-hub'),
                'CANCELLED' => __('لغوشده', 'omniseller-hub'),
                'FAILED' => __('ناموفق (قابل تلاش مجدد)', 'omniseller-hub'),
            ];
            $conflictSource = [];
            foreach (array_merge($campaigns, $activeCampaigns) as $conflictCampaign) {
                $conflictSource[(int) $conflictCampaign->id] = $conflictCampaign;
            }
            $conflictMap = OSH_Campaigns::conflictMap(array_values($conflictSource));
            $calendarDays = [];
            for ($dayOffset = 0; $dayOffset < 30; $dayOffset++) {
                $day = wp_date('Y-m-d', strtotime("+{$dayOffset} days"));
                $names = [];
                foreach ($calendarCampaigns as $row) {
                    if (OSH_Campaigns::normalizeStatus($row->status) === 'CANCELLED') {
                        continue;
                    }
                    if (substr($row->start_at, 0, 10) <= $day && substr($row->end_at, 0, 10) >= $day) {
                        $names[] = $row->name;
                    }
                }
                if ($names) $calendarDays[$day] = $names;
            }
            $startParts = $editing ? OSH_Utils::mysqlToJalaliParts((string) $editing->start_at) : null;
            $endParts = $editing ? OSH_Utils::mysqlToJalaliParts((string) $editing->end_at) : null;
            ?>
            <section class="osh-panel">
                <h2><?php echo $editing ? esc_html__('ویرایش کمپین', 'omniseller-hub') : esc_html__('کمپین جدید', 'omniseller-hub'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form osh-wizard">
                    <?php OSH_Plugin::nonceField('osh_save_campaign'); ?>
                    <input type="hidden" name="action" value="osh_save_campaign">
                    <input type="hidden" name="campaign_id" value="<?php echo esc_attr($editing->id ?? 0); ?>">
                    <div class="osh-wizard-steps">
                        <button type="button" class="osh-step is-active" data-osh-step="1"><?php echo esc_html__('۱. نام و تخفیف', 'omniseller-hub'); ?></button>
                        <button type="button" class="osh-step" data-osh-step="2"><?php echo esc_html__('۲. محصولات و کانال', 'omniseller-hub'); ?></button>
                        <button type="button" class="osh-step" data-osh-step="3"><?php echo esc_html__('۳. زمان و تأیید', 'omniseller-hub'); ?></button>
                    </div>
                    <fieldset class="osh-wizard-step" data-step="1">
                        <legend><?php echo esc_html__('نام و مقدار تخفیف', 'omniseller-hub'); ?></legend>
                        <div class="osh-fields">
                            <label><?php echo esc_html__('نام کمپین', 'omniseller-hub'); ?><input type="text" name="name" required data-osh-req="1" placeholder="<?php echo esc_attr__('مثلاً بلک فرایدی', 'omniseller-hub'); ?>" value="<?php echo esc_attr($editing->name ?? ''); ?>"></label>
                            <label><?php echo esc_html__('توضیحات', 'omniseller-hub'); ?><input type="text" name="description" maxlength="190" value="<?php echo esc_attr($editing->description ?? ''); ?>"></label>
                            <label><?php echo esc_html__('نوع تخفیف', 'omniseller-hub'); ?><select name="type"><option value="percent" <?php selected($editing->type ?? 'percent', 'percent'); ?>><?php echo esc_html__('درصدی', 'omniseller-hub'); ?></option><option value="fixed" <?php selected($editing->type ?? '', 'fixed'); ?>><?php echo esc_html__('مبلغ ثابت', 'omniseller-hub'); ?></option><option value="set" <?php selected($editing->type ?? '', 'set'); ?>><?php echo esc_html__('قیمت فروش مستقیم', 'omniseller-hub'); ?></option></select></label>
                            <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="amount" step="0.01" min="0" value="<?php echo esc_attr($editing->amount ?? 10); ?>" required data-osh-req="1"></label>
                            <label><?php echo esc_html__('گردکردن به', 'omniseller-hub'); ?><input type="number" name="round_to" min="1" value="<?php echo esc_attr($editing->round_to ?? 1000); ?>"></label>
                        </div>
                        <div class="osh-inline"><button type="button" class="button button-primary" data-osh-wizard-next><?php echo esc_html__('مرحله بعد', 'omniseller-hub'); ?></button></div>
                    </fieldset>
                    <fieldset class="osh-wizard-step" data-step="2">
                        <legend><?php echo esc_html__('محصولات و کانال‌ها', 'omniseller-hub'); ?></legend>
                        <div class="osh-fields">
                            <label class="osh-wide"><?php echo esc_html__('دسته‌بندی‌ها (اختیاری؛ چندتایی)', 'omniseller-hub'); ?><select name="categories[]" multiple size="5" aria-label="<?php echo esc_attr__('دسته‌بندی‌های کمپین', 'omniseller-hub'); ?>"><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected(in_array((int) $cat->term_id, $editingCategories, true)); ?>><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                            <input type="hidden" name="category" value="<?php echo esc_attr((string) ($editingCategories[0] ?? 0)); ?>">
                            <input type="hidden" name="categories_provided" value="1">
                        </div>
                        <p class="osh-help"><?php echo esc_html__('اگر محصول خاصی انتخاب نشود، همه محصولات دسته‌های انتخاب‌شده مشمول می‌شوند؛ اگر هیچ دسته‌ای انتخاب نشود، همه محصولات.', 'omniseller-hub'); ?></p>
                        <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="osh-campaign-products">
                        <div class="osh-fields">
                            <label class="osh-wide"><?php echo esc_html__('محصولات (چندتایی)', 'omniseller-hub'); ?><select id="osh-campaign-products" name="products[]" multiple size="8" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($products as $campaignProduct) : ?><option value="<?php echo esc_attr($campaignProduct->get_id()); ?>" <?php selected(in_array($campaignProduct->get_id(), $editingProducts, true)); ?>><?php echo esc_html($campaignProduct->get_name()); ?></option><?php endforeach; ?></select></label>
                            <label class="osh-wide"><?php echo esc_html__('تنوع‌های خاص (اختیاری؛ اگر انتخاب شوند فقط همان‌ها مشمول‌اند)', 'omniseller-hub'); ?><select name="variations[]" multiple size="5" data-osh-variations-for="osh-campaign-products"><?php foreach ($availableVariations as $availableVariation) : ?><option value="<?php echo esc_attr($availableVariation['pair']); ?>" <?php selected(in_array((int) explode(':', $availableVariation['pair'])[1], $editingVariations, true)); ?>><?php echo esc_html($availableVariation['label']); ?></option><?php endforeach; ?></select></label>
                            <label><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?><select name="channels[]" multiple size="3"><?php foreach ($channels as $channel) : ?><option value="<?php echo esc_attr($channel->channel_key); ?>" <?php selected(in_array($channel->channel_key, $editingChannels, true)); ?>><?php echo esc_html($channel->label); ?></option><?php endforeach; ?></select></label>
                        </div>
                        <div class="osh-inline"><button type="button" class="button" data-osh-wizard-back><?php echo esc_html__('مرحله قبل', 'omniseller-hub'); ?></button><button type="button" class="button button-primary" data-osh-wizard-next><?php echo esc_html__('مرحله بعد', 'omniseller-hub'); ?></button></div>
                    </fieldset>
                    <fieldset class="osh-wizard-step" data-step="3">
                        <legend><?php echo esc_html__('زمان و گزینه‌های نمایش', 'omniseller-hub'); ?></legend>
                        <p class="osh-help"><?php echo esc_html__('تاریخ‌ها بر پایه تقویم شمسی و منطقه زمانی سایت ثبت و نمایش داده می‌شوند؛ ورود دستی (مثل ۱۴۰۵/۱۰/۰۵) یا انتخاب از تقویم هر دو پشتیبانی می‌شود.', 'omniseller-hub'); ?></p>
                        <div class="osh-fields">
                            <label><?php echo esc_html__('تاریخ شروع (شمسی)', 'omniseller-hub'); ?><?php echo OSH_Utils::jalaliField(['name' => 'start_jdate', 'id' => 'start_jdate', 'value' => OSH_Utils::mysqlToJalaliDate((string) ($editing->start_at ?? '')), 'required' => true]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Helper escapes every attribute and text. ?></label>
                            <label><?php echo esc_html__('ساعت شروع', 'omniseller-hub'); ?><input type="number" name="start_hour" min="0" max="23" required data-osh-req="1" value="<?php echo esc_attr((string) ($startParts['hour'] ?? 0)); ?>"></label>
                            <label><?php echo esc_html__('دقیقه شروع', 'omniseller-hub'); ?><input type="number" name="start_minute" min="0" max="59" required data-osh-req="1" value="<?php echo esc_attr((string) ($startParts['minute'] ?? 0)); ?>"></label>
                            <label><?php echo esc_html__('تاریخ پایان (شمسی)', 'omniseller-hub'); ?><?php echo OSH_Utils::jalaliField(['name' => 'end_jdate', 'id' => 'end_jdate', 'value' => OSH_Utils::mysqlToJalaliDate((string) ($editing->end_at ?? '')), 'required' => true]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Helper escapes every attribute and text. ?></label>
                            <label><?php echo esc_html__('ساعت پایان', 'omniseller-hub'); ?><input type="number" name="end_hour" min="0" max="23" required data-osh-req="1" value="<?php echo esc_attr((string) ($endParts['hour'] ?? 0)); ?>"></label>
                            <label><?php echo esc_html__('دقیقه پایان', 'omniseller-hub'); ?><input type="number" name="end_minute" min="0" max="59" required data-osh-req="1" value="<?php echo esc_attr((string) ($endParts['minute'] ?? 0)); ?>"></label>
                        </div>
                        <div class="osh-fields">
                            <label class="osh-check"><input type="checkbox" name="show_label" <?php checked($editing ? (int) $editing->show_label : 1); ?>> <?php echo esc_html__('نمایش برچسب کمپین', 'omniseller-hub'); ?></label>
                            <label class="osh-check"><input type="checkbox" name="show_strikethrough" <?php checked($editing ? (int) $editing->show_strikethrough : 1); ?>> <?php echo esc_html__('نمایش قیمت قبلی خط‌خورده', 'omniseller-hub'); ?></label>
                            <label class="osh-check"><input type="checkbox" name="overwrite_owned" <?php checked($editing && OSH_Campaigns::ownershipPolicy((int) $editing->id) === 'overwrite'); ?>> <?php echo esc_html__('بازنویسی قیمت‌های کانال متعلق به قاعده/دستی (پیش‌فرض: حفظ مالکیت)', 'omniseller-hub'); ?></label>
                        </div>
                        <div class="osh-inline">
                            <button type="button" class="button" data-osh-wizard-back><?php echo esc_html__('مرحله قبل', 'omniseller-hub'); ?></button>
                            <button class="button button-secondary" name="phase" value="preview"><?php echo esc_html__('پیش‌نمایش', 'omniseller-hub'); ?></button>
                            <button class="button button-primary" name="phase" value="save"><?php echo esc_html__('ذخیره کمپین', 'omniseller-hub'); ?></button>
                        </div>
                    </fieldset>
                </form>
            </section>

            <?php if ($preview && isset($preview['campaign'])) : ?>
                <section class="osh-panel">
                    <h2><?php echo esc_html__('پیش‌نمایش کمپین «', 'omniseller-hub'); ?><?php echo esc_html($preview['campaign']->name); ?>»</h2>
                    <p class="osh-help"><?php echo esc_html__('فقط نمایش است؛ هیچ قیمتی تغییر نکرده. برای اعمال، دکمه «اعمال همین کمپین» را بزن.', 'omniseller-hub'); ?></p>
                    <div class="osh-inline">
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <?php OSH_Plugin::nonceField('osh_apply_campaign'); ?>
                            <input type="hidden" name="action" value="osh_apply_campaign">
                            <input type="hidden" name="campaign_id" value="<?php echo esc_attr((int) $preview['campaign']->id); ?>">
                            <input type="hidden" name="from_preview" value="1">
                            <input type="hidden" name="preview_token" value="<?php echo esc_attr((string) ($preview['token'] ?? '')); ?>">
                            <button class="button button-primary"><?php echo esc_html__('اعمال همین کمپین', 'omniseller-hub'); ?></button>
                        </form>
                    </div>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('مورد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت پایه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت کمپین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تغییر', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت قبلی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (empty($preview['rows'])) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('موردی برای پیش‌نمایش نبود.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($preview['rows'] as $row) : ?>
                        <?php $diff = (float) $row['new'] - (float) $row['base']; ?>
                        <tr><td><?php echo esc_html($row['label']); ?></td><td><?php echo esc_html($row['channel']); ?></td><td><?php echo wp_kses_post(wc_price($row['base'])); ?></td><td><?php echo wp_kses_post(wc_price($row['new'])); ?></td><td><?php echo esc_html(($diff >= 0 ? '+' : '−') . number_format_i18n(abs($diff)) . ' (' . (float) ($row['delta'] ?? 0) . esc_html__('٪', 'omniseller-hub') . ')'); ?></td><td><?php echo $row['old_sale'] === '' ? '—' : wp_kses_post(wc_price((float) $row['old_sale'])); ?></td><td><?php echo $row['skip'] !== '' ? '<span class="osh-pill muted">' . esc_html($row['skip']) . '</span>' : '<span class="osh-pill ok">' . esc_html__('قابل اعمال', 'omniseller-hub') . '</span>'; ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </section>
            <?php endif; ?>

            <?php
            $historyId = OSH_Plugin::getInt('history_id', 0);
            if ($historyId) :
                $historyCampaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $historyId));
                $historyCampaignLike = $wpdb->esc_like('cmp_') . '%';
                $historyRows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('price_history') . ' WHERE rule_id = %d AND batch_id LIKE %s ORDER BY id DESC LIMIT 200', $historyId, $historyCampaignLike));
                ?>
                <section class="osh-panel">
                    <h2><?php echo esc_html__('تاریخچه کمپین «', 'omniseller-hub'); ?><?php echo esc_html($historyCampaign->name ?? $historyId); ?>»</h2>
                    <p class="osh-help"><?php echo esc_html__('قیمت قبل/بعد هر محصول و تنوع در هر کانال. بازگردانی امن فقط با دکمه «پایان و بازگردانی» در فهرست کمپین‌ها انجام می‌شود. نبود تاریخچه به معنی بازگردانی موفق نیست.', 'omniseller-hub'); ?></p>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت قبل', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت بعد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$historyRows) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('تاریخچه‌ای برای این کمپین ثبت نشده است؛ این وضعیت شاهد بازگردانی موفق نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($historyRows as $historyRow) : $historyProduct = wc_get_product((int) $historyRow->variation_id ?: (int) $historyRow->product_id); ?>
                        <tr>
                            <td><?php echo esc_html(OSH_Utils::jdate($historyRow->created_at)); ?></td>
                            <td><?php echo esc_html($historyProduct ? $historyProduct->get_name() : '#' . $historyRow->product_id); ?></td>
                            <td><?php echo esc_html($historyRow->variation_id ?: '—'); ?></td>
                            <td><?php echo esc_html(OSH_Plugin::channelLabel((string) $historyRow->channel_key)); ?></td>
                            <td><?php echo wp_kses_post(wc_price((float) $historyRow->old_price)); ?></td>
                            <td><?php echo wp_kses_post(wc_price((float) $historyRow->new_price)); ?></td>
                            <td><span class="osh-pill <?php echo $historyRow->status === 'applied' ? 'ok' : ($historyRow->status === 'failed' ? 'danger' : ($historyRow->status === 'skipped' ? 'warn' : ($historyRow->status === 'undone' ? 'ok' : 'muted'))); ?>"><?php echo esc_html(OSH_Reports::historyStatusLabel((string) $historyRow->status)); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </section>
            <?php endif; ?>

            <section class="osh-panel">
                <h2><?php echo esc_html__('کمپین‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('سیاست عدم انباشت: دو کمپین که هم‌زمان روی یک محصول/تنوع و کانال مشترک اثر بگذارند اعمال نمی‌شوند. کمپین دسته‌محور هم در این بررسی شمرده می‌شود. پیش‌فرض مالکیت: قیمت‌های کانال متعلق به قاعده یا تنظیم دستی حفظ و در پیش‌نمایش/اجرا «ردشده» گزارش می‌شوند؛ بازنویسی فقط با تیک صریح همین کمپین انجام می‌شود.', 'omniseller-hub'); ?></p>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('نام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تخفیف', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('انتخاب‌های صریح', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تداخل', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدامات', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$campaigns) : ?><tr class="osh-empty-row"><td colspan="8"><div class="osh-empty is-compact"><?php echo esc_html__('کمپینی ساخته نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($campaigns as $campaign) : $campaignStatus = OSH_Campaigns::normalizeStatus($campaign->status); ?>
                    <tr>
                        <td><?php echo esc_html($campaign->name); ?></td>
                        <td><?php echo esc_html(OSH_Utils::jdate($campaign->start_at)); ?> <?php echo esc_html__('تا', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Utils::jdate($campaign->end_at)); ?></td>
                        <td><?php if ($campaign->type === 'percent') : ?><?php echo esc_html($campaign->amount); ?><?php echo esc_html__('٪', 'omniseller-hub'); ?><?php elseif ($campaign->type === 'fixed') : ?><?php echo wp_kses_post(wc_price((float) $campaign->amount)); ?><?php else : ?><?php echo esc_html__('قیمت فروش: ', 'omniseller-hub'); ?><?php echo wp_kses_post(wc_price((float) $campaign->amount)); ?><?php endif; ?></td>
                        <td><?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), array_map([OSH_Plugin::class, 'channelLabel'], array_filter(array_map('trim', explode(',', (string) $campaign->channels)))))); ?><br><small class="muted"><?php echo esc_html__('مالکیت غیرکمپینی:', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Campaigns::ownershipPolicy((int) $campaign->id) === 'overwrite' ? esc_html__('بازنویسی صریح', 'omniseller-hub') : esc_html__('حفظ', 'omniseller-hub')); ?></small></td>
                        <td><?php echo esc_html($counts[(int) $campaign->id] ?? 0); ?></td>
                        <td><span class="osh-pill <?php echo $campaignStatus === 'ACTIVE' ? 'ok' : ($campaignStatus === 'FAILED' ? 'danger' : ($campaignStatus === 'SCHEDULED' ? 'warn' : 'muted')); ?>"><?php echo esc_html($statusLabels[$campaignStatus] ?? $campaignStatus); ?></span></td>
                        <td><?php $rowConflicts = $conflictMap[(int) $campaign->id] ?? []; ?><?php if ($rowConflicts) : ?><span class="osh-pill muted" title="<?php echo esc_attr(implode(esc_html__('، ', 'omniseller-hub'), array_map(static fn ($conflictRow) => $conflictRow['name'] . ' (' . $conflictRow['items'] . ')', $rowConflicts))); ?>">⚠️ <?php echo esc_html(count($rowConflicts)); ?> <?php echo esc_html__('تداخل', 'omniseller-hub'); ?></span><?php else : ?>—<?php endif; ?></td>
                        <td class="osh-row-actions">
                            <?php if (in_array($campaignStatus, ['DRAFT', 'SCHEDULED', 'FAILED'], true)) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این کمپین اعمال شود؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_apply_campaign'); ?><input type="hidden" name="action" value="osh_apply_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><button class="button"><?php echo esc_html__('اعمال', 'omniseller-hub'); ?></button></form>
                            <?php endif; ?>
                            <?php if (in_array($campaignStatus, ['ACTIVE', 'FAILED', 'SCHEDULED'], true)) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('کمپین پایان یابد و قیمت‌های اعمال‌شده بازگردانی شوند؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_end_campaign'); ?><input type="hidden" name="action" value="osh_end_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><input type="hidden" name="mode" value="COMPLETED"><button class="button"><?php echo esc_html__('پایان و بازگردانی', 'omniseller-hub'); ?></button></form>
                            <?php endif; ?>
                            <?php if (in_array($campaignStatus, ['DRAFT', 'SCHEDULED', 'ACTIVE', 'FAILED'], true)) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این کمپین لغو و قیمت‌های اعمال‌شده بازگردانی شوند؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_end_campaign'); ?><input type="hidden" name="action" value="osh_end_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><input type="hidden" name="mode" value="CANCELLED"><button class="button"><?php echo esc_html__('لغو', 'omniseller-hub'); ?></button></form>
                            <?php endif; ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-campaigns', 'campaign_id' => (int) $campaign->id], admin_url('admin.php'))); ?>"><?php echo esc_html__('ویرایش', 'omniseller-hub'); ?></a>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-campaigns', 'history_id' => (int) $campaign->id], admin_url('admin.php'))); ?>"><?php echo esc_html__('تاریخچه', 'omniseller-hub'); ?></a>
                            <?php $deleteCheck = OSH_Campaigns::canDelete((int) $campaign->id); ?>
                            <?php if ($deleteCheck['ok']) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این کمپین حذف شود؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_delete_campaign'); ?><input type="hidden" name="action" value="osh_delete_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php if ($campaignPages > 1) : ?>
                    <div class="osh-inline">
                        <?php for ($pageNumber = 1; $pageNumber <= $campaignPages; $pageNumber++) : ?>
                            <a class="button<?php echo $pageNumber === $campaignPage ? ' button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'osh-campaigns', 'campaign_page' => $pageNumber], admin_url('admin.php'))); ?>"><?php echo esc_html(number_format_i18n($pageNumber)); ?></a>
                        <?php endfor; ?>
                        <span class="muted"><?php echo esc_html(sprintf(esc_html__('%s کمپین', 'omniseller-hub'), number_format_i18n($campaignTotal))); ?></span>
                    </div>
                <?php endif; ?>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('تقویم ۳۰ روز آینده', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('روز', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کمپین‌های فعال', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$calendarDays) : ?><tr class="osh-empty-row"><td colspan="2"><div class="osh-empty is-compact"><?php echo esc_html__('کمپینی در ۳۰ روز آینده زمان‌بندی نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($calendarDays as $calendarDay => $calendarNames) : ?>
                    <tr><td><?php echo esc_html(OSH_Utils::jdate($calendarDay . ' 00:00:00', false)); ?></td><td><?php foreach ($calendarNames as $calendarName) : ?><span class="osh-pill ok"><?php echo esc_html($calendarName); ?></span> <?php endforeach; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <?php
        });
    }

    /** Validates posted "parent:variation" pairs without allowing malformed rows or foreign variations. */
    public static function parseCampaignVariations($raw): array
    {
        if ($raw === null || $raw === '') {
            return ['ok' => true, 'pairs' => [], 'error' => ''];
        }
        if (!is_array($raw)) {
            return ['ok' => false, 'pairs' => [], 'error' => __('شناسه تنوع نامعتبر است.', 'omniseller-hub')];
        }
        $pairs = [];
        $seen = [];
        foreach ($raw as $pair) {
            if (!is_scalar($pair)) {
                return ['ok' => false, 'pairs' => [], 'error' => __('شناسه تنوع نامعتبر است.', 'omniseller-hub')];
            }
            $pairText = sanitize_text_field(wp_unslash((string) $pair));
            if (!preg_match('/^[1-9]\d*:[1-9]\d*$/D', $pairText)) {
                return ['ok' => false, 'pairs' => [], 'error' => __('شناسه تنوع نامعتبر است.', 'omniseller-hub')];
            }
            [$parentId, $variationId] = array_map('intval', explode(':', $pairText));
            $variation = function_exists('wc_get_product') ? wc_get_product($variationId) : null;
            if (!$variation || (int) $variation->get_parent_id() !== $parentId) {
                return ['ok' => false, 'pairs' => [], 'error' => __('تنوع انتخاب‌شده متعلق به محصول والد نیست.', 'omniseller-hub')];
            }
            $pairKey = $parentId . ':' . $variationId;
            if (!isset($seen[$pairKey])) {
                $seen[$pairKey] = true;
                $pairs[] = [$parentId, $variationId];
            }
        }
        return ['ok' => true, 'pairs' => $pairs, 'error' => ''];
    }

    /** Reads a Jalali date + time input, with legacy datetime-local fallback for old clients/tests. */
    private static function campaignDateFromPost(string $prefix, string $legacyKey): array
    {
        $jdateKey = $prefix . '_jdate';
        if (OSH_Plugin::postHas($jdateKey)) {
            $parts = OSH_Utils::parseJalali(OSH_Plugin::postInput($jdateKey));
            if (!$parts) {
                return ['ok' => false, 'value' => '', 'error' => __('تاریخ شمسی نامعتبر است.', 'omniseller-hub')];
            }
            $hourRaw = OSH_Utils::latinDigits(trim(OSH_Plugin::postInput($prefix . '_hour')));
            $minuteRaw = OSH_Utils::latinDigits(trim(OSH_Plugin::postInput($prefix . '_minute')));
            if (!preg_match('/^\d{1,2}$/D', $hourRaw) || !preg_match('/^\d{1,2}$/D', $minuteRaw)) {
                return ['ok' => false, 'value' => '', 'error' => __('ساعت و دقیقه کمپین نامعتبر است.', 'omniseller-hub')];
            }
            $mysql = OSH_Utils::jalaliToMysql($parts[0], $parts[1], $parts[2], (int) $hourRaw, (int) $minuteRaw);
            if ($mysql === null) {
                return ['ok' => false, 'value' => '', 'error' => __('تاریخ یا ساعت شمسی واردشده در منطقه زمانی سایت معتبر نیست (مثلاً ساعت ناموجود در تغییر ساعت).', 'omniseller-hub')];
            }
            return ['ok' => true, 'value' => $mysql, 'error' => ''];
        }
        if (OSH_Plugin::postHas($legacyKey)) {
            $mysql = OSH_Utils::localInputToMysql(OSH_Plugin::postText($legacyKey));
            if ($mysql === null) {
                return ['ok' => false, 'value' => '', 'error' => __('تاریخ شروع یا پایان کمپین معتبر نیست.', 'omniseller-hub')];
            }
            return ['ok' => true, 'value' => $mysql, 'error' => ''];
        }
        return ['ok' => true, 'value' => '', 'error' => ''];
    }

    public static function saveCampaign(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_campaign');
        global $wpdb;
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-campaigns', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $id = OSH_Plugin::postInt('campaign_id', 0);
        $amountValue = OSH_Plugin::postFiniteNumber('amount');
        if ($amountValue === null) {
            OSH_Plugin::redirect('osh-campaigns', __('مقدار تخفیف باید عددی متناهی باشد.', 'omniseller-hub'), 'error');
        }
        $startInput = self::campaignDateFromPost('start', 'start_at');
        if (!$startInput['ok']) {
            OSH_Plugin::redirect('osh-campaigns', $startInput['error'], 'error');
        }
        $endInput = self::campaignDateFromPost('end', 'end_at');
        if (!$endInput['ok']) {
            OSH_Plugin::redirect('osh-campaigns', $endInput['error'], 'error');
        }
        $categoriesProvided = OSH_Plugin::postInput('categories_provided', '') === '1' || array_key_exists('categories', $_POST);
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', OSH_Plugin::postIdList('categories')), static fn ($categoryId) => $categoryId > 0)));
        if (!$categoryIds && !$categoriesProvided) {
            $legacyCategory = OSH_Plugin::postInt('category', 0);
            if ($legacyCategory !== 0) {
                $categoryIds = [$legacyCategory];
            }
        }
        $data = [
            'name' => OSH_Plugin::postText('name'),
            'description' => OSH_Plugin::postText('description'),
            'start_at' => $startInput['value'],
            'end_at' => $endInput['value'],
            'type' => OSH_Plugin::postKey('type', 'percent'),
            'amount' => $amountValue,
            'round_to' => max(1, min(1_000_000, OSH_Plugin::postInt('round_to', 1000))),
            'channels' => implode(',', array_values(array_intersect(['woocommerce', 'telegram', 'bale'], OSH_Plugin::postKeyList('channels')))),
            'category_id' => $categoryIds[0] ?? 0,
            'category_ids' => implode(',', $categoryIds),
            'show_label' => OSH_Plugin::postHas('show_label') ? 1 : 0,
            'show_strikethrough' => OSH_Plugin::postHas('show_strikethrough') ? 1 : 0
        ];
        $productIds = [];
        foreach (OSH_Plugin::postArray('products') as $rawProductId) {
            $productId = is_scalar($rawProductId) ? (int) $rawProductId : 0;
            if ($productId <= 0 || !wc_get_product($productId)) {
                OSH_Plugin::redirect('osh-campaigns', __('محصول انتخاب‌شده پیدا نشد.', 'omniseller-hub'), 'error');
            }
            $productIds[] = $productId;
        }
        $productIds = array_values(array_unique($productIds));
        $variationCheck = self::parseCampaignVariations(OSH_Plugin::postArray('variations'));
        if (!$variationCheck['ok']) {
            OSH_Plugin::redirect('osh-campaigns', $variationCheck['error'], 'error');
        }
        $variationPairs = $variationCheck['pairs'];
        $check = OSH_Campaigns::validate($data);
        if (!$check['ok']) {
            OSH_Plugin::redirect('osh-campaigns', implode(' · ', $check['errors']), 'error');
        }
        if ($categoryIds) {
            $categoryCheck = OSH_Admin_Products::validatePriceCategory($categoryIds);
            if (!$categoryCheck['ok']) {
                OSH_Plugin::redirect('osh-campaigns', $categoryCheck['error'], 'error');
            }
        }
        if (!$productIds && !$categoryIds) {
            OSH_Plugin::redirect('osh-campaigns', __('حداقل یک محصول یا یک دسته‌بندی انتخاب کن.', 'omniseller-hub'), 'error');
        }
        $phase = OSH_Plugin::postInput('phase', 'save');
        $overwrite = OSH_Plugin::postHas('overwrite_owned');
        if ($id) {
            $existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
            if (!$existing) {
                OSH_Plugin::redirect('osh-campaigns', __('کمپین برای ویرایش پیدا نشد.', 'omniseller-hub'), 'error');
            }
            $existingStatus = OSH_Campaigns::normalizeStatus($existing->status);
            if ($existingStatus === 'ACTIVE') {
                OSH_Plugin::redirect('osh-campaigns', __('کمپین در حال اجراست؛ اول آن را پایان بده.', 'omniseller-hub'), 'error');
            }
            if (OSH_Campaigns::hasAppliedState($id)) {
                OSH_Plugin::redirect('osh-campaigns', __('این کمپین قیمت اعمال‌شده دارد؛ ابتدا آن را پایان و بازگردانی کنید و سپس ویرایش کنید.', 'omniseller-hub'), 'error');
            }
            if (!OSH_Campaigns::canTransition($existing->status, 'SCHEDULED')) {
                OSH_Plugin::redirect('osh-campaigns', __('وضعیت فعلی کمپین اجازه ذخیره دوباره را نمی‌دهد.', 'omniseller-hub'), 'error');
            }
        }
        if ($phase === 'preview') {
            // Preview is strictly read-only: no campaign row, no selection rows,
            // no schedule and no price change until the manager confirms.
            $previewData = $data;
            $previewData['updated_at'] = current_time('mysql');
            $previewCampaign = (object) array_merge($previewData, [
                'id' => $id,
                'status' => $id ? (string) ($existing->status ?? 'SCHEDULED') : 'DRAFT',
            ]);
            $rows = OSH_Campaigns::previewSelection(
                $previewCampaign,
                $productIds,
                $variationPairs,
                40,
                $overwrite ? 'overwrite' : 'skip'
            );
            set_transient('osh_campaign_preview_' . get_current_user_id(), [
                'campaign' => $previewCampaign,
                'rows' => $rows,
                'token' => wp_generate_password(20, false),
                'fingerprint' => md5((string) wp_json_encode([$previewData, $productIds, $variationPairs, $overwrite])),
                'base_fingerprint' => $id > 0 ? self::previewFingerprint($id) : '',
                'in_memory' => true,
                'editing_id' => $id,
                'data' => $previewData,
                'product_ids' => $productIds,
                'variation_pairs' => $variationPairs,
                'overwrite_owned' => $overwrite,
            ], 10 * MINUTE_IN_SECONDS);
            OSH_Plugin::redirect('osh-campaigns', __('پیش‌نمایش آماده است؛ هنوز هیچ قیمتی تغییر نکرده و کمپین ذخیره یا زمان‌بندی نشده است.', 'omniseller-hub'));
        }
        $engineLock = OSH_Campaigns::acquireEngineLock();
        if ($engineLock === '') {
            OSH_Plugin::redirect('osh-campaigns', __('عملیات کمپین در حال اجراست؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub'), 'error');
        }
        $saved = self::persistCampaign($data, $productIds, $variationPairs, $overwrite, $id);
        OSH_Campaigns::releaseEngineLock($engineLock);
        if (empty($saved['ok'])) {
            OSH_Plugin::redirect('osh-campaigns', (string) ($saved['error'] ?? __('ذخیره کمپین ناموفق بود.', 'omniseller-hub')), 'error');
        }
        delete_transient('osh_campaign_preview_' . get_current_user_id());
        OSH_Plugin::redirect('osh-campaigns', __('کمپین ذخیره شد.', 'omniseller-hub'));
    }

    /**
     * Persists a campaign and its explicit selection (used by save and by
     * confirmed preview/apply).
     *
     * @param int[] $productIds
     * @param array<int, array{0:int,1:int}> $variationPairs
     * @return array{ok:bool,id?:int,error?:string}
     */
    private static function persistCampaign(array $data, array $productIds, array $variationPairs, bool $overwrite, int $id = 0): array
    {
        global $wpdb;
        $data['updated_at'] = current_time('mysql');
        $data['status'] = 'SCHEDULED';
        if ($id > 0) {
            $existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
            if (!$existing) {
                return ['ok' => false, 'error' => __('کمپین برای ویرایش پیدا نشد.', 'omniseller-hub')];
            }
            if (OSH_Campaigns::hasAppliedState($id)) {
                return ['ok' => false, 'error' => __('این کمپین قیمت اعمال‌شده دارد؛ ابتدا آن را پایان و بازگردانی کنید و سپس ویرایش کنید.', 'omniseller-hub')];
            }
            if ($wpdb->update(OSH_Plugin::table('campaigns'), $data, ['id' => $id]) === false) {
                return ['ok' => false, 'error' => __('ذخیره کمپین ناموفق بود.', 'omniseller-hub')];
            }
        } else {
            $data['created_at'] = current_time('mysql');
            if (!$wpdb->insert(OSH_Plugin::table('campaigns'), $data) || (int) $wpdb->insert_id <= 0) {
                return ['ok' => false, 'error' => __('ثبت کمپین ناموفق بود.', 'omniseller-hub')];
            }
            $id = (int) $wpdb->insert_id;
        }
        OSH_Campaigns::setOwnershipPolicy($id, $overwrite ? 'overwrite' : 'skip');
        if ($wpdb->delete(OSH_Plugin::table('campaign_products'), ['campaign_id' => $id], ['%d']) === false) {
            return ['ok' => false, 'id' => $id, 'error' => __('به‌روزرسانی محصولات کمپین ناموفق بود.', 'omniseller-hub')];
        }
        foreach ($productIds as $productId) {
            if ($wpdb->insert(OSH_Plugin::table('campaign_products'), ['campaign_id' => $id, 'product_id' => $productId, 'variation_id' => 0], ['%d', '%d', '%d']) === false) {
                return ['ok' => false, 'id' => $id, 'error' => __('ذخیره محصولات کمپین ناموفق بود.', 'omniseller-hub')];
            }
        }
        foreach ($variationPairs as [$parentId, $variationId]) {
            if ($wpdb->insert(OSH_Plugin::table('campaign_products'), ['campaign_id' => $id, 'product_id' => $parentId, 'variation_id' => $variationId], ['%d', '%d', '%d']) === false) {
                return ['ok' => false, 'id' => $id, 'error' => __('ذخیره تنوع‌های کمپین ناموفق بود.', 'omniseller-hub')];
            }
        }
        OSH_Campaigns::flushTargetCache();
        OSH_Plugin::audit('campaign_saved', 'campaign', $id, [
            'name' => (string) ($data['name'] ?? ''),
            'products' => count($productIds),
            'variations' => count($variationPairs),
            'channels' => (string) ($data['channels'] ?? ''),
            'categories' => array_values(array_filter(array_map('intval', explode(',', (string) ($data['category_ids'] ?? ''))))),
        ]);
        self::rescheduleCampaign($id);
        return ['ok' => true, 'id' => $id];
    }

    /** Stable snapshot fingerprint: anything that changes targets, dates or discounts invalidates the shown preview. */
    private static function previewFingerprint(int $id): string
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            return '';
        }
        $selection = $wpdb->get_results($wpdb->prepare('SELECT product_id, variation_id FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d ORDER BY product_id ASC, variation_id ASC', $id));
        return md5((string) wp_json_encode([$campaign, $selection, OSH_Campaigns::ownershipPolicy($id)]));
    }

    /** Schedules exactly the next campaign action for its current state. */
    public static function rescheduleCampaign(int $id): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('osh_campaign_start', [$id], 'omniseller-hub');
            as_unschedule_all_actions('osh_campaign_end', [$id], 'omniseller-hub');
        }
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            return;
        }
        $status = OSH_Campaigns::normalizeStatus($campaign->status);
        $now = time();
        $start = OSH_Utils::toTimestamp($campaign->start_at);
        $end = OSH_Utils::toTimestamp($campaign->end_at);
        if ($status === 'ACTIVE') {
            if ($end !== null && $end > $now) {
                as_schedule_single_action($end, 'osh_campaign_end', [$id], 'omniseller-hub');
            }
            return;
        }
        if ($status === 'SCHEDULED' && $start !== null) {
            if ($end !== null && $end <= $now) {
                // Already expired while still scheduled: let catch-up close it truthfully.
                as_schedule_single_action($now + 1, 'osh_campaign_catchup', [], 'omniseller-hub');
                return;
            }
            as_schedule_single_action(max($now + 1, $start), 'osh_campaign_start', [$id], 'omniseller-hub');
            if ($end !== null && $end > $now) {
                // Also guard the end if the start action is delayed or lost.
                as_schedule_single_action($end, 'osh_campaign_end', [$id], 'omniseller-hub');
            }
        }
    }

    /** Ensures the server-side campaign catch-up runs even without admin page loads. */
    public static function ensureCatchupSchedule(): void
    {
        if (!function_exists('as_schedule_recurring_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }
        if (as_next_scheduled_action('osh_campaign_catchup', [], 'omniseller-hub') === false) {
            as_schedule_recurring_action(time() + 60, 5 * MINUTE_IN_SECONDS, 'osh_campaign_catchup', [], 'omniseller-hub');
        }
    }

    /** Action Scheduler callback for campaign catch-up (no admin session required). */
    public static function campaignCron(): void
    {
        self::catchUpCampaigns();
    }

    public static function adminCatchUpCampaigns(): void
    {
        if (!current_user_can(OSH_Plugin::CAP)) {
            return;
        }
        if (get_transient('osh_campaign_admin_catchup')) {
            return;
        }
        set_transient('osh_campaign_admin_catchup', 1, MINUTE_IN_SECONDS);
        self::catchUpCampaigns();
    }

    public static function applyCampaignHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_apply_campaign');
        global $wpdb;
        $id = OSH_Plugin::postInt('campaign_id', 0);
        $fromPreview = OSH_Plugin::postInput('from_preview', '') === '1';
        $preview = get_transient('osh_campaign_preview_' . get_current_user_id());
        if ($fromPreview) {
            $postedToken = OSH_Plugin::postInput('preview_token', '');
            $expectedFingerprint = is_array($preview) ? md5((string) wp_json_encode([
                (array) ($preview['data'] ?? []),
                array_values(array_map('intval', (array) ($preview['product_ids'] ?? []))),
                (array) ($preview['variation_pairs'] ?? []),
                !empty($preview['overwrite_owned']),
            ])) : '';
            $validPreview = is_array($preview)
                && !empty($preview['in_memory'])
                && $postedToken !== ''
                && hash_equals((string) ($preview['token'] ?? ''), $postedToken)
                && hash_equals($expectedFingerprint, (string) ($preview['fingerprint'] ?? ''))
                && (int) ($preview['editing_id'] ?? 0) === $id
                && ($id <= 0 || (isset($preview['base_fingerprint']) && hash_equals(self::previewFingerprint($id), (string) $preview['base_fingerprint'])));
            delete_transient('osh_campaign_preview_' . get_current_user_id());
            if (!$validPreview) {
                OSH_Plugin::redirect('osh-campaigns', __('پیش‌نمایش کمپین کهنه یا نامعتبر است؛ دوباره پیش‌نمایش بگیر.', 'omniseller-hub'), 'error');
            }
            $engineLock = OSH_Campaigns::acquireEngineLock();
            if ($engineLock === '') {
                OSH_Plugin::redirect('osh-campaigns', __('عملیات کمپین در حال اجراست؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub'), 'error');
            }
            $saved = self::persistCampaign(
                (array) ($preview['data'] ?? []),
                array_values(array_map('intval', (array) ($preview['product_ids'] ?? []))),
                (array) ($preview['variation_pairs'] ?? []),
                !empty($preview['overwrite_owned']),
                $id
            );
            OSH_Campaigns::releaseEngineLock($engineLock);
            if (empty($saved['ok'])) {
                OSH_Plugin::redirect('osh-campaigns', (string) ($saved['error'] ?? __('ذخیره کمپین ناموفق بود.', 'omniseller-hub')), 'error');
            }
            $id = (int) $saved['id'];
        } else {
            delete_transient('osh_campaign_preview_' . get_current_user_id());
        }
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            OSH_Plugin::redirect('osh-campaigns', __('کمپین پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $status = OSH_Campaigns::normalizeStatus($campaign->status);
        if (in_array($status, ['COMPLETED', 'CANCELLED'], true)) {
            OSH_Plugin::redirect('osh-campaigns', __('کمپین پایان‌یافته یا لغوشده دوباره اعمال نمی‌شود؛ ویرایش و ذخیره آن را دوباره زمان‌بندی می‌کند.', 'omniseller-hub'), 'error');
        }
        $now = time();
        $start = OSH_Utils::toTimestamp($campaign->start_at);
        $end = OSH_Utils::toTimestamp($campaign->end_at);
        if ($start === null || $end === null) {
            OSH_Plugin::redirect('osh-campaigns', __('تاریخ شروع یا پایان کمپین معتبر نیست.', 'omniseller-hub'), 'error');
        }
        if ($status === 'ACTIVE') {
            OSH_Plugin::redirect('osh-campaigns', __('این کمپین در حال اجراست.', 'omniseller-hub'), 'error');
        }
        $campaignLike = $wpdb->esc_like('cmp_') . '%';
        $openRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status IN ('applied','pending','ending')", $id, $campaignLike));
        if ($openRows > 0 && $status !== 'FAILED') {
            OSH_Plugin::redirect('osh-campaigns', __('این کمپین از قبل اعمال شده است؛ اول آن را پایان بده یا بازگردانی کن.', 'omniseller-hub'), 'error');
        }
        if ($end <= $now) {
            if (in_array($status, ['SCHEDULED', 'FAILED'], true)) {
                OSH_Campaigns::expireUnapplied($campaign, 'manual_apply_expired');
                self::rescheduleCampaign($id);
            }
            OSH_Plugin::redirect('osh-campaigns', __('زمان پایان کمپین گذشته است.', 'omniseller-hub'), 'error');
        }
        if ($start > $now) {
            $conflict = OSH_Campaigns::conflict($campaign);
            if ($conflict) {
                OSH_Campaigns::transition($id, 'FAILED');
                OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'schedule', 'error' => mb_substr(sanitize_text_field($conflict), 0, 200)]);
                OSH_Plugin::redirect('osh-campaigns', __('زمان‌بندی انجام نشد: ', 'omniseller-hub') . $conflict, 'error');
            }
            OSH_Campaigns::transition($id, 'SCHEDULED');
            self::rescheduleCampaign($id);
            OSH_Plugin::redirect('osh-campaigns', __('کمپین تا زمان شروع زمان‌بندی شد.', 'omniseller-hub'));
        }
        $result = OSH_Campaigns::apply($id);
        if (empty($result['ok'])) {
            // The engine already persists FAILED on conflicts/exceptions; make sure
            // no failure path can leave the campaign looking successful/completed.
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
            if ($row && !in_array(OSH_Campaigns::normalizeStatus($row->status), ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
                OSH_Campaigns::transition($id, 'FAILED');
            }
            OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'apply', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            self::rescheduleCampaign($id);
            OSH_Plugin::redirect('osh-campaigns', $result['error'] ?? __('اعمال ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::rescheduleCampaign($id);
        $type = $result['applied'] > 0 ? 'success' : 'error';
        OSH_Plugin::redirect('osh-campaigns', sprintf(__('اعمال: %d قیمت تغییر کرد؛ %d مورد رد شد.', 'omniseller-hub'), $result['applied'], $result['skipped']), $type);
    }

    public static function endCampaignHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_end_campaign');
        $id = OSH_Plugin::postInt('campaign_id', 0);
        $mode = OSH_Plugin::postInput('mode', 'COMPLETED');
        $status = OSH_Campaigns::normalizeStatus($mode) === 'CANCELLED' || strtolower($mode) === 'cancelled' ? 'CANCELLED' : 'COMPLETED';
        delete_transient('osh_campaign_preview_' . get_current_user_id());
        $result = OSH_Campaigns::end($id, $status);
        self::rescheduleCampaign($id);
        if (empty($result['ok'])) {
            OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'end', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان کمپین ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            OSH_Plugin::redirect('osh-campaigns', $result['error'] ?? __('پایان کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::redirect('osh-campaigns', sprintf(__('کمپین پایان یافت: %d قیمت بازگردانده شد، %d مورد رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']));
    }

    public static function deleteCampaignHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_campaign');
        global $wpdb;
        $id = OSH_Plugin::postInt('campaign_id', 0);
        $engineLock = OSH_Campaigns::acquireEngineLock();
        if ($engineLock === '') {
            OSH_Plugin::redirect('osh-campaigns', __('عملیات کمپین در حال اجراست؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub'), 'error');
        }
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            OSH_Campaigns::releaseEngineLock($engineLock);
            OSH_Plugin::redirect('osh-campaigns', __('کمپین پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $check = OSH_Campaigns::canDelete($id);
        if (!$check['ok']) {
            OSH_Campaigns::releaseEngineLock($engineLock);
            OSH_Plugin::redirect('osh-campaigns', $check['reason'], 'error');
        }
        $announcements = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . OSH_Campaign_Announcements::table() . ' WHERE campaign_id = %d', $id)) ?: [];
        foreach ($announcements as $announcementId) {
            $wpdb->delete(OSH_Campaign_Announcements::partsTable(), ['announcement_id' => (int) $announcementId], ['%d']);
            $wpdb->delete(OSH_Campaign_Announcements::table(), ['id' => (int) $announcementId], ['%d']);
        }
        $policyMap = get_option('osh_campaign_ownership_policies', []);
        if (is_array($policyMap) && array_key_exists($id, $policyMap)) {
            unset($policyMap[$id]);
            update_option('osh_campaign_ownership_policies', $policyMap, false);
        }
        if ($wpdb->delete(OSH_Plugin::table('campaign_products'), ['campaign_id' => $id], ['%d']) === false) {
            OSH_Campaigns::releaseEngineLock($engineLock);
            OSH_Plugin::redirect('osh-campaigns', __('حذف انتخاب‌های کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        if ($wpdb->delete(OSH_Plugin::table('campaigns'), ['id' => $id], ['%d']) !== 1) {
            OSH_Campaigns::releaseEngineLock($engineLock);
            OSH_Plugin::redirect('osh-campaigns', __('حذف کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Campaigns::releaseEngineLock($engineLock);
        delete_transient('osh_campaign_preview_' . get_current_user_id());
        OSH_Plugin::audit('campaign_deleted', 'campaign', $id, ['announcements_removed' => count($announcements)]);
        self::rescheduleCampaign($id);
        OSH_Plugin::redirect('osh-campaigns', __('کمپین حذف شد.', 'omniseller-hub'));
    }

    /**
     * Cron/admin catch-up: applies due campaigns, retries failed ones and
     * closes expired ones. Runs under one advisory lock and walks the whole
     * keyset in bounded pages with per-campaign error isolation, so one broken
     * campaign cannot stop the rest or be silently skipped by a LIMIT.
     */
    public static function catchUpCampaigns(): void
    {
        if (!OSH_Plugin::wooActive()) {
            return;
        }
        global $wpdb;
        $lock = OSH_DB::acquireLock('campaign_catchup', 0);
        if ($lock === '') {
            return;
        }
        try {
            $table = OSH_Plugin::table('campaigns');
            $pageSize = max(1, min(200, (int) apply_filters('osh_campaign_catchup_page_size', 50)));
            $maxPages = max(1, (int) apply_filters('osh_campaign_catchup_max_pages', 200));
            $deadline = microtime(true) + max(1, (int) apply_filters('osh_campaign_catchup_budget', 20));

            // 1. Due scheduled campaigns (canonical plus legacy rows during migration window).
            $cursor = 0;
            for ($page = 0; $page < $maxPages && microtime(true) < $deadline; $page++) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$table} WHERE status IN ('SCHEDULED','scheduled') AND start_at <= %s AND end_at > %s AND id > %d ORDER BY id ASC LIMIT %d",
                    current_time('mysql'),
                    current_time('mysql'),
                    $cursor,
                    $pageSize
                )) ?: [];
                if (!$rows) {
                    break;
                }
                foreach ($rows as $campaign) {
                    $cursor = max($cursor, (int) $campaign->id);
                    try {
                        $result = OSH_Campaigns::apply((int) $campaign->id);
                        if (empty($result['ok'])) {
                            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", (int) $campaign->id));
                            if ($row && !in_array(OSH_Campaigns::normalizeStatus($row->status), ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
                                OSH_Campaigns::transition((int) $campaign->id, 'FAILED');
                            }
                            OSH_Plugin::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_apply', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال خودکار کمپین ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
                        }
                        OSH_Plugin::audit('campaign_catchup_applied', 'campaign', (int) $campaign->id, $result);
                        self::rescheduleCampaign((int) $campaign->id);
                    } catch (Throwable $error) {
                        OSH_Plugin::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_apply', 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200), 'isolated' => true]);
                    }
                }
                if (count($rows) < $pageSize) {
                    break;
                }
            }

            // 2. Retry FAILED campaigns slowly; the conflict may have ended since.
            if (!get_transient('osh_blocked_campaign_retry')) {
                set_transient('osh_blocked_campaign_retry', 1, 5 * MINUTE_IN_SECONDS);
                $cursor = 0;
                for ($page = 0; $page < $maxPages && microtime(true) < $deadline; $page++) {
                    $rows = $wpdb->get_results($wpdb->prepare(
                        "SELECT * FROM {$table} WHERE status IN ('FAILED','blocked') AND start_at <= %s AND end_at > %s AND id > %d ORDER BY id ASC LIMIT %d",
                        current_time('mysql'),
                        current_time('mysql'),
                        $cursor,
                        $pageSize
                    )) ?: [];
                    if (!$rows) {
                        break;
                    }
                    foreach ($rows as $campaign) {
                        $cursor = max($cursor, (int) $campaign->id);
                        try {
                            $result = OSH_Campaigns::apply((int) $campaign->id);
                            OSH_Plugin::audit('campaign_blocked_retry', 'campaign', (int) $campaign->id, $result);
                            self::rescheduleCampaign((int) $campaign->id);
                        } catch (Throwable $error) {
                            OSH_Plugin::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_retry', 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200), 'isolated' => true]);
                        }
                    }
                    if (count($rows) < $pageSize) {
                        break;
                    }
                }
            }

            // 3. Expired active/scheduled/failed campaigns are auto-closed; applied state is restored safely.
            $cursor = 0;
            for ($page = 0; $page < $maxPages && microtime(true) < $deadline; $page++) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$table} WHERE status IN ('ACTIVE','SCHEDULED','FAILED','running','scheduled','blocked') AND end_at <= %s AND id > %d ORDER BY id ASC LIMIT %d",
                    current_time('mysql'),
                    $cursor,
                    $pageSize
                )) ?: [];
                if (!$rows) {
                    break;
                }
                foreach ($rows as $campaign) {
                    $cursor = max($cursor, (int) $campaign->id);
                    try {
                        $status = OSH_Campaigns::normalizeStatus($campaign->status);
                        if (in_array($status, ['SCHEDULED', 'FAILED'], true) && !OSH_Campaigns::hasAppliedState((int) $campaign->id)) {
                            $result = OSH_Campaigns::expireUnapplied($campaign, 'catchup_expired');
                            OSH_Plugin::audit('campaign_catchup_expired', 'campaign', (int) $campaign->id, $result);
                        } else {
                            $result = OSH_Campaigns::end((int) $campaign->id, 'COMPLETED');
                            if (empty($result['ok'])) {
                                OSH_Plugin::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_end', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان خودکار کمپین ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
                            }
                            OSH_Plugin::audit('campaign_catchup_ended', 'campaign', (int) $campaign->id, $result);
                        }
                        self::rescheduleCampaign((int) $campaign->id);
                    } catch (Throwable $error) {
                        OSH_Plugin::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_expire', 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200), 'isolated' => true]);
                    }
                }
                if (count($rows) < $pageSize) {
                    break;
                }
            }
        } finally {
            OSH_DB::releaseLock($lock);
        }
    }

    public static function campaignStart(int $id): void
    {
        global $wpdb;
        $table = OSH_Plugin::table('campaigns');
        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$campaign) {
            $result = OSH_Campaigns::apply($id);
            if (empty($result['ok'])) {
                OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'start', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            }
            self::rescheduleCampaign($id);
            OSH_Plugin::audit('campaign_started_scheduled', 'campaign', $id, $result);
            return;
        }
        // Delayed callbacks must never apply a cancelled/completed/edited-away campaign.
        $status = OSH_Campaigns::normalizeStatus($campaign->status);
        if (!in_array($status, ['SCHEDULED', 'FAILED'], true)) {
            OSH_Plugin::audit('campaign_start_ignored', 'campaign', $id, ['status' => $status]);
            self::rescheduleCampaign($id);
            return;
        }
        $end = OSH_Utils::toTimestamp((string) $campaign->end_at);
        if ($end !== null && $end <= time()) {
            $result = OSH_Campaigns::expireUnapplied($campaign, 'scheduled_start_expired');
            if (empty($result['ok'])) {
                OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'start', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            }
            self::rescheduleCampaign($id);
            return;
        }
        $result = OSH_Campaigns::apply($id);
        if (empty($result['ok'])) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
            if ($row && !in_array(OSH_Campaigns::normalizeStatus($row->status), ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
                OSH_Campaigns::transition($id, 'FAILED');
            }
            OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'start', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
        }
        self::rescheduleCampaign($id);
        OSH_Plugin::audit('campaign_started_scheduled', 'campaign', $id, $result);
    }

    public static function campaignEnd(int $id): void
    {
        global $wpdb;
        $table = OSH_Plugin::table('campaigns');
        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$campaign) {
            $result = OSH_Campaigns::end($id, 'COMPLETED');
            if (empty($result['ok'])) {
                OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'end_scheduled', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            }
            self::rescheduleCampaign($id);
            OSH_Plugin::audit('campaign_ended_scheduled', 'campaign', $id, $result);
            return;
        }
        $status = OSH_Campaigns::normalizeStatus($campaign->status);
        // A delayed end callback must not overwrite an explicit cancellation/completion or finish a draft that never started.
        if (in_array($status, ['CANCELLED', 'COMPLETED', 'DRAFT'], true)) {
            OSH_Plugin::audit('campaign_end_ignored', 'campaign', $id, ['status' => $status]);
            self::rescheduleCampaign($id);
            return;
        }
        if ($status === 'SCHEDULED') {
            $end = OSH_Utils::toTimestamp((string) $campaign->end_at);
            if ($end !== null && $end <= time()) {
                $result = OSH_Campaigns::expireUnapplied($campaign, 'scheduled_end_expired');
                if (empty($result['ok'])) {
                    OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'end_scheduled', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
                }
                self::rescheduleCampaign($id);
                return;
            }
            OSH_Plugin::audit('campaign_end_ignored', 'campaign', $id, ['status' => $status, 'reason' => 'not_running']);
            self::rescheduleCampaign($id);
            return;
        }
        $result = OSH_Campaigns::end($id, 'COMPLETED');
        if (empty($result['ok'])) {
            OSH_Plugin::audit('campaign_failed', 'campaign', $id, ['phase' => 'end_scheduled', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
        }
        self::rescheduleCampaign($id);
        OSH_Plugin::audit('campaign_ended_scheduled', 'campaign', $id, $result);
    }

    public static function campaignBadge(): void
    {
        global $product;
        if (!$product) {
            return;
        }
        $label = (string) $product->get_meta('_osh_campaign_label');
        if ($label === '' && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $label = $parent ? (string) $parent->get_meta('_osh_campaign_label') : '';
        }
        if ($label !== '') {
            echo '<span class="osh-campaign-badge">🏷 ' . esc_html($label) . '</span>';
        }
    }

    public static function frontAssets(): void
    {
        if (function_exists('is_woocommerce') && (is_woocommerce() || is_product())) {
            wp_enqueue_style('osh-front', OSH_Plugin::assetUrl('front.css'), [], OSH_VERSION);
        }
    }

    /** Hide the struck-through regular price when a campaign disables it. */
    public static function campaignSalePrice($priceHtml, $regularPrice, $salePrice)
    {
        global $product;
        if ($product && $product->get_meta('_osh_campaign_id') && !$product->get_meta('_osh_campaign_strike')) {
            return wc_price($salePrice);
        }
        return $priceHtml;
    }
}
