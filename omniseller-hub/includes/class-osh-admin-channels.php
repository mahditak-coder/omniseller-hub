<?php
/**
 * Admin channel connection, messaging preview/save/test/publish and publication template handlers.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Admin_Channels
{
    public static function pageChannels(): void
    {
        OSH_Admin_UI::shell(__('کانال‌ها', 'omniseller-hub'), __('اتصال کامل تلگرام و بله و وضعیت کانال‌های فروش', 'omniseller-hub'), function (): void {
            self::messagingPanel('telegram');
            self::messagingPanel('bale');
            $activeChannelKeys = ['woocommerce', 'telegram', 'bale']; $stateSummary = array_values(array_filter(OSH_Channel_State::summary(), static fn ($row) => in_array($row->channel_key, $activeChannelKeys, true))); $stateRows = array_values(array_filter(OSH_Channel_State::recent(25), static fn ($row) => in_array($row->channel_key, $activeChannelKeys, true))); $stateLabels = ['draft' => __('پیش‌نویس', 'omniseller-hub'), 'queued' => __('در صف', 'omniseller-hub'), 'published' => __('منتشرشده', 'omniseller-hub'), 'unpublished' => __('برداشته‌شده', 'omniseller-hub'), 'blocked' => __('مسدود (قاعده خودکار)', 'omniseller-hub'), 'failed' => __('ناموفق', 'omniseller-hub'), 'unknown' => __('نامشخص', 'omniseller-hub')]; $channelLabels = ['woocommerce' => __('ووکامرس', 'omniseller-hub'), 'telegram' => __('تلگرام', 'omniseller-hub'), 'bale' => __('بله', 'omniseller-hub')]; ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('وضعیت محصول در کانال‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('«تغییر پس از انتشار» یعنی قیمت یا موجودی محصول پس از آخرین انتشار موفق عوض شده و پیام کانال قدیمی است؛ به معنی ارسال خودکار نیست.', 'omniseller-hub'); ?></p>
                <div class="osh-inline">
                    <?php if (!$stateSummary) : ?><span class="muted"><?php echo esc_html__('هنوز وضعیتی ثبت نشده است.', 'omniseller-hub'); ?></span><?php endif; ?>
                    <?php foreach ($stateSummary as $stateRow) : ?><span class="osh-pill muted"><?php echo esc_html(($channelLabels[$stateRow->channel_key] ?? $stateRow->channel_key) . ': ' . ($stateLabels[$stateRow->state] ?? $stateRow->state) . ' ' . $stateRow->n); ?></span><?php endforeach; ?>
                </div>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه پیام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین تأیید', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تغییر پس از انتشار', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$stateRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز محصولی در کانال ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($stateRows as $stateRow) : $drifted = $stateRow->state === 'published' && OSH_Channel_State::drifted($stateRow); ?>
                    <tr>
                        <td><?php echo esc_html(get_the_title((int) ($stateRow->variation_id ?: $stateRow->product_id)) ?: '#' . $stateRow->product_id); ?><?php echo $stateRow->variation_id ? ' <small class="muted">/ ' . esc_html($stateRow->variation_id) . '</small>' : ''; ?></td>
                        <td><?php echo esc_html($channelLabels[$stateRow->channel_key] ?? $stateRow->channel_key); ?></td>
                        <td><span class="osh-pill <?php echo $stateRow->state === 'published' ? 'ok' : ($stateRow->state === 'failed' ? 'danger' : 'muted'); ?>"><?php echo esc_html($stateLabels[$stateRow->state] ?? $stateRow->state); ?></span></td>
                        <td><?php echo $stateRow->remote_id ? '<code>' . esc_html($stateRow->remote_id) . '</code>' : '—'; ?></td>
                        <td><?php echo esc_html($stateRow->last_confirmed_at ? OSH_Utils::jdate($stateRow->last_confirmed_at) : '—'); ?></td>
                        <td><?php echo $drifted ? '<span class="osh-pill muted">' . esc_html__('محتوا تغییر کرده (قیمت/موجودی/رسانه)', 'omniseller-hub') . '</span>' : '—'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <?php
        });
    }

    /**
     * One shared connection panel for every Telegram-compatible messenger so
     * Telegram and Bale cannot drift apart in fields or safety checks.
     */
    public static function messagingPanel(string $key): void
    {
        $connector = OSH_Connector_Registry::get($key);
        if (!$connector) {
            return;
        }
        $label = $connector->label();
        $token = OSH_Plugin::channelToken($key);
        $channel = OSH_Plugin::channel($key);
        $settings = $channel ? (json_decode((string) $channel->settings, true) ?: []) : [];
        $status = $connector->status();
        $products = OSH_Admin_Products::pickerProducts();
        $templates = OSH_Templates::forChannel($key);
        $defaultTemplate = OSH_Templates::defaultFor($key);
        $preview = get_transient('osh_' . $key . '_preview_' . get_current_user_id());
        $botHint = $key === 'telegram'
            ? __('توکن ربات را از <strong>@BotFather</strong> در تلگرام بگیر', 'omniseller-hub')
            : __('توکن بازوی بله را از <strong>@botfather</strong> در بله بگیر', 'omniseller-hub');
        ?>
        <section class="osh-panel">
            <h2><?php echo esc_html__('اتصال', 'omniseller-hub'); ?> <?php echo esc_html($label); ?></h2>
            <p class="osh-help"><?php echo wp_kses_post($botHint); ?> <?php echo esc_html__('و وارد کن. توکن رمزنگاری‌شده و فقط برای مدیر فروشگاه قابل مشاهده است.', 'omniseller-hub'); ?> <span class="osh-pill <?php echo esc_attr($token ? 'ok' : 'muted'); ?>"><?php echo esc_html($token ? esc_html__('توکن ذخیره شده', 'omniseller-hub') : esc_html__('بدون توکن', 'omniseller-hub')); ?></span> <span class="osh-pill <?php echo esc_attr($status['verified'] ? 'ok' : 'muted'); ?>"><?php echo esc_html($status['detail']); ?></span></p>
            <p class="osh-help"><?php echo esc_html__('«آزمایش اتصال و دسترسی کانال» فقط اعتبار توکن و اجازه انتشار ربات در مقصد را بررسی می‌کند و به معنی ارسال پیام آزمایشی نیست.', 'omniseller-hub'); ?></p>
            <details class="osh-advanced"><summary><?php echo esc_html__('راهنمای گام‌به‌گام اتصال', 'omniseller-hub'); ?></summary>
                <ol class="osh-list">
                    <li><?php echo esc_html__('در', 'omniseller-hub'); ?> <?php echo $key === 'telegram' ? wp_kses(__('تلگرام، ربات <strong>@BotFather</strong>', 'omniseller-hub'), ['strong' => []]) : wp_kses(__('بله، ربات <strong>@botfather</strong>', 'omniseller-hub'), ['strong' => []]); ?> <?php echo esc_html__('یک ربات بساز و توکن بگیر.', 'omniseller-hub'); ?></li>
                    <li><?php echo esc_html__('همان ربات را در کانال یا گروه مقصد', 'omniseller-hub'); ?> <strong><?php echo esc_html__('ادمین', 'omniseller-hub'); ?></strong> <?php echo esc_html__('کن تا اجازه انتشار داشته باشد.', 'omniseller-hub'); ?></li>
                    <li><?php echo esc_html__('توکن و نشانی کانال مقصد (مثلاً', 'omniseller-hub'); ?> <code>@mychannel</code><?php echo esc_html__(') را همین‌جا ذخیره کن.', 'omniseller-hub'); ?></li>
                    <li><?php echo esc_html__('دکمه «آزمایش اتصال و دسترسی کانال» را بزن. این آزمایش به معنی ارسال پیام آزمایشی نیست.', 'omniseller-hub'); ?></li>
                </ol>
            </details>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                <?php OSH_Plugin::nonceField('osh_save_' . $key); ?>
                <input type="hidden" name="action" value="osh_save_<?php echo esc_attr($key); ?>">
                <div class="osh-fields">
                    <label><?php echo esc_html__('توکن ربات', 'omniseller-hub'); ?><input type="password" name="token" value="" placeholder="<?php echo esc_attr($token ? esc_html__('ذخیره شده؛ برای تغییر وارد کن', 'omniseller-hub') : '123456:ABC...'); ?>" autocomplete="off"></label>
                    <label><?php echo esc_html__('کانال یا گروه مقصد', 'omniseller-hub'); ?><input type="text" name="chat_id" value="<?php echo esc_attr($settings['chat_id'] ?? ''); ?>" placeholder="<?php echo esc_attr__('@mychannel یا -100...', 'omniseller-hub'); ?>"></label>
                    <label><?php echo esc_html__('رفتار محصول ناموجود', 'omniseller-hub'); ?><select name="stock_action"><option value="update" <?php selected($settings['stock_action'] ?? 'update', 'update'); ?>><?php echo esc_html__('پیام به‌روزرسانی شود و «ناموجود» نشان دهد', 'omniseller-hub'); ?></option><option value="unpublish" <?php selected($settings['stock_action'] ?? 'update', 'unpublish'); ?>><?php echo esc_html__('پیام از کانال برداشته شود', 'omniseller-hub'); ?></option></select></label>
                </div>
                <button class="button button-primary"><?php echo esc_html__('ذخیره اتصال', 'omniseller-hub'); ?></button>
            </form>
            <div class="osh-inline">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php OSH_Plugin::nonceField('osh_test_' . $key); ?><input type="hidden" name="action" value="osh_test_<?php echo esc_attr($key); ?>"><button class="button button-secondary" <?php disabled(!$token); ?>><?php echo esc_html__('آزمایش اتصال و دسترسی کانال', 'omniseller-hub'); ?></button></form>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-templates')); ?>"><?php echo esc_html__('مدیریت قالب‌های انتشار', 'omniseller-hub'); ?></a>
            </div>
            <?php if ($products) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_preview_' . $key); ?>
                    <input type="hidden" name="action" value="osh_preview_<?php echo esc_attr($key); ?>">
                    <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="<?php echo esc_attr('osh-channel-product-' . $key); ?>">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('محصول برای انتشار', 'omniseller-hub'); ?><select id="<?php echo esc_attr('osh-channel-product-' . $key); ?>" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($products as $tp) : ?><option value="<?php echo esc_attr($tp->get_id()); ?>"><?php echo esc_html($tp->get_name()); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('قالب این پیام', 'omniseller-hub'); ?><select name="template_id"><option value="0"><?php echo esc_html__('قالب پیش‌فرض کانال', 'omniseller-hub'); ?><?php echo $defaultTemplate ? ' (' . esc_html($defaultTemplate->name) . ')' : ''; ?></option><?php foreach ($templates as $template) : ?><option value="<?php echo esc_attr($template->id); ?>"><?php echo esc_html($template->name); ?></option><?php endforeach; ?></select></label>
                    </div>
                    <button class="button button-secondary"><?php echo esc_html__('پیش‌نمایش و بررسی آمادگی', 'omniseller-hub'); ?></button>
                </form>
            <?php else : ?>
                <p class="muted"><?php echo esc_html__('برای پیش‌نمایش، حداقل یک محصول منتشرشده لازم است.', 'omniseller-hub'); ?></p>
            <?php endif; ?>
            <?php if ($preview) : ?>
                <div class="osh-preview">
                    <div class="osh-inline">
                        <span class="osh-pill <?php echo !empty($preview['ready']) ? 'ok' : 'danger'; ?>"><?php echo !empty($preview['ready']) ? esc_html__('آماده انتشار', 'omniseller-hub') : esc_html__('نیازمند اصلاح', 'omniseller-hub'); ?></span>
                        <span class="osh-pill muted"><?php echo esc_html(OSH_Media::modeLabel((string) ($preview['mode'] ?? 'text'))); ?></span>
                        <span class="osh-pill <?php echo (int) ($preview['length'] ?? 0) <= (int) ($preview['limit'] ?? 0) ? 'ok' : 'danger'; ?>"><?php echo esc_html(number_format_i18n((int) ($preview['length'] ?? 0)) . ' / ' . number_format_i18n((int) ($preview['limit'] ?? 1024)) . esc_html__(' کاراکتر', 'omniseller-hub')); ?></span>
                    </div>
                    <?php if (!empty($preview['video'])) : ?><video class="osh-preview-img" src="<?php echo esc_url($preview['video']); ?>" controls preload="metadata"></video><?php elseif (!empty($preview['image'])) : ?><img class="osh-preview-img" src="<?php echo esc_url($preview['image']); ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                    <?php if (!empty($preview['checks'])) : ?>
                        <ul class="osh-checks">
                            <?php foreach ((array) $preview['checks'] as $check) : ?>
                                <li><span class="osh-pill <?php echo !empty($check['ok']) ? 'ok' : (!empty($check['warning']) ? 'muted' : 'danger'); ?>"><?php echo !empty($check['ok']) ? '✓' : (!empty($check['warning']) ? '!' : '×'); ?></span> <?php echo esc_html((string) ($check['label'] ?? '')); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($preview['warnings'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('هشدار', 'omniseller-hub'); ?></span> <?php echo esc_html(implode(' ', (array) $preview['warnings'])); ?></p><?php endif; ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                        <?php OSH_Plugin::nonceField('osh_publish_' . $key); ?>
                        <input type="hidden" name="action" value="osh_publish_<?php echo esc_attr($key); ?>">
                        <input type="hidden" name="product_id" value="<?php echo esc_attr($preview['id']); ?>">
                        <input type="hidden" name="template_id" value="<?php echo esc_attr($preview['template_id'] ?? 0); ?>">
                        <label><?php echo esc_html__('متن نهایی (قابل ویرایش برای همین ارسال)', 'omniseller-hub'); ?><textarea name="caption" rows="10" maxlength="<?php echo esc_attr(OSH_Templates::MAX_BODY); ?>"><?php echo esc_textarea((string) ($preview['caption'] ?? '')); ?></textarea></label>
                        <?php $storedOverride = (string) get_post_meta((int) $preview['id'], '_osh_caption_' . $key, true); ?>
                        <?php if ($storedOverride !== '') : ?>
                            <div class="osh-state is-warning">
                                <strong><?php echo esc_html__('برای این محصول در این کانال یک متن ذخیره‌شدهٔ اختصاصی وجود دارد و در پیش‌نمایش و ارسال دستی به‌جای قالب کانال استفاده می‌شود (همگام‌سازی خودکار قالب کانال را دوباره می‌سازد).', 'omniseller-hub'); ?></strong>
                                <label class="osh-check"><input type="checkbox" name="remove_override" value="1"> <?php echo esc_html__('حذف متن ذخیره‌شده و بازگشت به قالب کانال', 'omniseller-hub'); ?></label>
                            </div>
                        <?php endif; ?>
                        <label class="osh-check"><input type="checkbox" name="save_override" value="1"> <?php echo esc_html__('این متن برای همین محصول ذخیره شود (قالب اصلی تغییر نمی‌کند)', 'omniseller-hub'); ?></label>
                        <button class="button button-primary" <?php disabled(!$token || empty($preview['ready'])); ?>><?php echo esc_html__('ارسال این پیام به', 'omniseller-hub'); ?> <?php echo esc_html($label); ?></button>
                    </form>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    public static function pageTemplates(): void
    {
        $editId = OSH_Plugin::getAbsint('edit');
        $editing = $editId > 0 ? OSH_Templates::get($editId) : null;
        $defaults = OSH_Templates::defaults();
        $body = $editing ? (string) $editing->body : ($defaults['standard']['body'] ?? '');
        $name = $editing ? (string) $editing->name : '';
        $scope = $editing ? (string) $editing->channel_key : '';
        $active = $editing ? (int) $editing->is_active === 1 : true;
        $preview = get_transient('osh_template_preview_' . get_current_user_id());
        $channelLabels = ['' => __('مشترک (تلگرام و بله)', 'omniseller-hub'), 'telegram' => __('فقط تلگرام', 'omniseller-hub'), 'bale' => __('فقط بله', 'omniseller-hub')];
        $omitLabels = ['description' => __('توضیح کامل', 'omniseller-hub'), 'attributes' => __('ویژگی‌ها', 'omniseller-hub'), 'short_description' => __('توضیح کوتاه', 'omniseller-hub'), 'hashtags' => __('هشتگ‌ها', 'omniseller-hub'), 'campaign_name' => __('نام کمپین', 'omniseller-hub'), 'campaign_end' => __('پایان کمپین', 'omniseller-hub')];
        $products = OSH_Admin_Products::pickerProducts([], ['publish', 'draft', 'private']);
        OSH_Admin_UI::shell(__('قالب‌های انتشار', 'omniseller-hub'), __('متن پیام تلگرام و بله را یک‌بار حرفه‌ای بساز و برای هر محصول بازاستفاده کن', 'omniseller-hub'), function () use ($editing, $body, $name, $scope, $active, $preview, $channelLabels, $omitLabels, $products): void {
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قالب‌های موجود', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('قالب‌های پیش‌فرض سیستمی حذف نمی‌شوند و همیشه قابل بازیابی‌اند. قالب شخصی را می‌توانید بسازید، کپی کنید یا حذف کنید. حذف قالب، پیام‌های قبلاً منتشرشده و اطلاعات محصول را تغییر نمی‌دهد.', 'omniseller-hub'); ?></p>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('نام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('پیش‌فرض', 'omniseller-hub'); ?></th><th><?php echo esc_html__('عملیات', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php foreach (OSH_Templates::all() as $template) : ?>
                    <?php
                    $isDefaultTelegram = (int) get_option('osh_template_default_telegram', 0) === (int) $template->id;
                    $isDefaultBale = (int) get_option('osh_template_default_bale', 0) === (int) $template->id;
                    $compatibleTelegram = $template->channel_key === '' || $template->channel_key === 'telegram';
                    $compatibleBale = $template->channel_key === '' || $template->channel_key === 'bale';
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($template->name); ?></strong><small class="muted"><?php echo esc_html($template->slug); ?></small></td>
                        <td><?php echo esc_html($channelLabels[$template->channel_key] ?? $template->channel_key); ?></td>
                        <td><span class="osh-pill <?php echo (int) $template->is_system === 1 ? 'muted' : 'ok'; ?>"><?php echo (int) $template->is_system === 1 ? esc_html__('سیستمی', 'omniseller-hub') : esc_html__('شخصی', 'omniseller-hub'); ?></span></td>
                        <td><span class="osh-pill <?php echo (int) $template->is_active === 1 ? 'ok' : 'muted'; ?>"><?php echo (int) $template->is_active === 1 ? esc_html__('فعال', 'omniseller-hub') : esc_html__('غیرفعال', 'omniseller-hub'); ?></span></td>
                        <td>
                            <div class="osh-inline">
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php OSH_Plugin::nonceField('osh_set_template_default'); ?><input type="hidden" name="action" value="osh_set_template_default"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><input type="hidden" name="channel" value="telegram"><button class="button button-small" <?php disabled(!$compatibleTelegram || (int) $template->is_active !== 1); ?>><?php echo $isDefaultTelegram ? esc_html__('✓ پیش‌فرض تلگرام', 'omniseller-hub') : esc_html__('پیش‌فرض تلگرام', 'omniseller-hub'); ?></button></form>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php OSH_Plugin::nonceField('osh_set_template_default'); ?><input type="hidden" name="action" value="osh_set_template_default"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><input type="hidden" name="channel" value="bale"><button class="button button-small" <?php disabled(!$compatibleBale || (int) $template->is_active !== 1); ?>><?php echo $isDefaultBale ? esc_html__('✓ پیش‌فرض بله', 'omniseller-hub') : esc_html__('پیش‌فرض بله', 'omniseller-hub'); ?></button></form>
                            </div>
                        </td>
                        <td>
                            <div class="osh-inline">
                                <a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=osh-templates&edit=' . (int) $template->id)); ?>"><?php echo esc_html__('ویرایش', 'omniseller-hub'); ?></a>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php OSH_Plugin::nonceField('osh_duplicate_template'); ?><input type="hidden" name="action" value="osh_duplicate_template"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><button class="button button-small"><?php echo esc_html__('کپی', 'omniseller-hub'); ?></button></form>
                                <?php if ((int) $template->is_system !== 1) : ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این قالب شخصی حذف شود؟ پیام‌های منتشرشده تغییری نمی‌کنند.', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_delete_template'); ?><input type="hidden" name="action" value="osh_delete_template"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><button class="button button-small"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <div class="osh-inline">
                    <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=osh-templates&edit=0')); ?>"><?php echo esc_html__('قالب جدید', 'omniseller-hub'); ?></a>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('همه قالب‌های سیستمی به متن اولیه بازگردند؟ قالب‌های شخصی حذف نمی‌شوند.', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_restore_templates'); ?><input type="hidden" name="action" value="osh_restore_templates"><button class="button"><?php echo esc_html__('بازیابی قالب‌های پیش‌فرض', 'omniseller-hub'); ?></button></form>
                </div>
            </section>

            <section class="osh-panel">
                <h2><?php echo $editing ? esc_html__('ویرایش قالب: ', 'omniseller-hub') . esc_html($editing->name) : esc_html__('ساخت قالب جدید', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('فقط متن ساده پذیرفته می‌شود؛ HTML، جاوااسکریپت، شورت‌کد و PHP اجرا نمی‌شوند. متغیرها از اطلاعات واقعی همان محصول پر می‌شوند و خطی که مقدارش خالی است حذف می‌شود.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_save_template'); ?>
                    <input type="hidden" name="action" value="osh_save_template">
                    <input type="hidden" name="id" value="<?php echo esc_attr($editing ? (int) $editing->id : 0); ?>">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('نام قالب', 'omniseller-hub'); ?><input type="text" name="name" value="<?php echo esc_attr($name); ?>" required maxlength="190"></label>
                        <label><?php echo esc_html__('محدوده کانال', 'omniseller-hub'); ?><select name="channel_key"><?php foreach ($channelLabels as $key => $label) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected($scope, $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
                        <label class="osh-check"><input type="checkbox" name="is_active" value="1" <?php checked($active); ?>> <?php echo esc_html__('قالب فعال باشد', 'omniseller-hub'); ?></label>
                    </div>
                    <label><?php echo esc_html__('متن قالب', 'omniseller-hub'); ?><textarea name="body" rows="10" required maxlength="<?php echo esc_attr(OSH_Templates::MAX_BODY); ?>"><?php echo esc_textarea($body); ?></textarea></label>
                    <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول نمونه…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول نمونه', 'omniseller-hub'); ?>" data-osh-filter-select="osh-template-product">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('محصول نمونه برای پیش‌نمایش', 'omniseller-hub'); ?><select id="osh-template-product" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="any"><?php foreach ($products as $tp) : ?><option value="<?php echo esc_attr($tp->get_id()); ?>"><?php echo esc_html($tp->get_name()); ?><?php echo $tp->get_status() !== 'publish' ? ' (' . esc_html(OSH_Plugin::productStatusLabel((string) $tp->get_status())) . ')' : ''; ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('کانال پیش‌نمایش', 'omniseller-hub'); ?><select name="preview_channel"><option value="telegram"><?php echo esc_html__('تلگرام', 'omniseller-hub'); ?></option><option value="bale"><?php echo esc_html__('بله', 'omniseller-hub'); ?></option></select></label>
                    </div>
                    <div class="osh-inline">
                        <button class="button button-primary" name="phase" value="save"><?php echo esc_html__('ذخیره قالب', 'omniseller-hub'); ?></button>
                        <button class="button" name="phase" value="preview" <?php disabled(!$products); ?>><?php echo esc_html__('پیش‌نمایش با محصول انتخاب‌شده', 'omniseller-hub'); ?></button>
                    </div>
                </form>
                <?php if ($preview) : ?>
                    <div class="osh-preview">
                        <p><span class="osh-pill <?php echo !empty($preview['ok']) ? 'ok' : 'danger'; ?>"><?php echo !empty($preview['ok']) ? esc_html__('پیش‌نمایش آماده', 'omniseller-hub') : esc_html__('نیازمند اصلاح', 'omniseller-hub'); ?></span> <span class="osh-pill muted"><?php echo esc_html(($preview['channel'] ?? '') === 'bale' ? esc_html__('بله', 'omniseller-hub') : esc_html__('تلگرام', 'omniseller-hub')); ?></span> <span class="osh-pill muted"><?php echo esc_html(OSH_Media::modeLabel((string) ($preview['mode'] ?? 'text'))); ?></span> <span class="osh-pill <?php echo (int) ($preview['length'] ?? 0) <= (int) ($preview['limit'] ?? 0) ? 'ok' : 'danger'; ?>"><?php echo esc_html(number_format_i18n((int) ($preview['length'] ?? 0)) . ' / ' . number_format_i18n((int) ($preview['limit'] ?? 0)) . esc_html__(' کاراکتر', 'omniseller-hub')); ?></span></p>
                        <?php if (!empty($preview['video'])) : ?><video class="osh-preview-img" src="<?php echo esc_url($preview['video']); ?>" controls preload="metadata"></video><?php elseif (!empty($preview['image'])) : ?><img class="osh-preview-img" src="<?php echo esc_url($preview['image']); ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                        <pre class="osh-caption"><?php echo esc_html((string) ($preview['text'] ?? '')); ?></pre>
                        <?php if (!empty($preview['warnings'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('هشدار', 'omniseller-hub'); ?></span> <?php echo esc_html(implode(' ', (array) $preview['warnings'])); ?></p><?php endif; ?>
                        <?php if (!empty($preview['error'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('خطا', 'omniseller-hub'); ?></span> <?php echo esc_html((string) $preview['error']); ?></p><?php endif; ?>
                        <?php if (!empty($preview['omitted'])) : ?><p class="osh-help"><?php echo esc_html__('برای رعایت محدودیت طول، این بخش‌ها حذف شدند:', 'omniseller-hub'); ?> <?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), array_map(static fn ($key) => $omitLabels[$key] ?? $key, (array) $preview['omitted']))); ?>.</p><?php endif; ?>
                        <p class="osh-help"><?php echo esc_html__('این پیش‌نمایش هیچ پیامی ارسال نمی‌کند. برای انتشار واقعی از صفحه', 'omniseller-hub'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=osh-channels')); ?>"><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?></a> <?php echo esc_html__('استفاده کنید.', 'omniseller-hub'); ?></p>
                    </div>
                <?php endif; ?>
            </section>

            <details class="osh-advanced">
            <summary><?php echo esc_html__('متغیرهای قابل استفاده و متن دعوت به خرید', 'omniseller-hub'); ?></summary>
            <section class="osh-panel">
                <h2><?php echo esc_html__('متغیرهای قابل استفاده', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('متغیر ناشناخته باعث توقف انتشار می‌شود تا پیام خراب ارسال نشود. برای ویژگی خاص از شکل', 'omniseller-hub'); ?> <code>{attribute:pa_size}</code> <?php echo esc_html__('استفاده کنید.', 'omniseller-hub'); ?></p>
                <div class="osh-tags">
                    <?php foreach (OSH_Templates::variables() as $token => $label) : ?><span title="<?php echo esc_attr($label); ?>">{<?php echo esc_html($token); ?>}</span><?php endforeach; ?>
                </div>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_save_template_settings'); ?>
                    <input type="hidden" name="action" value="osh_save_template_settings">
                    <label><?php echo esc_html__('متن دعوت به خرید (متغیر {cta})', 'omniseller-hub'); ?><input type="text" name="cta" value="<?php echo esc_attr((string) get_option('osh_template_cta', esc_html__('برای مشاهده جزئیات و ثبت سفارش، وارد سایت شوید:', 'omniseller-hub'))); ?>" maxlength="190"></label>
                    <button class="button"><?php echo esc_html__('ذخیره متن دعوت', 'omniseller-hub'); ?></button>
                </form>
            </section>
            </details>
            <?php
        });
    }

    public static function saveTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_template');
        $id = OSH_Plugin::postAbsint('id', 0);
        $name = OSH_Plugin::postText('name');
        $body = OSH_Templates::sanitizeBody(OSH_Plugin::postInput('body'));
        $channel = OSH_Plugin::postKey('channel_key', '');
        if (!in_array($channel, ['', 'telegram', 'bale'], true)) {
            OSH_Plugin::redirect('osh-templates', __('محدوده کانال نامعتبر است.', 'omniseller-hub'), 'error', $id ? ['edit' => $id] : []);
        }
        if (OSH_Plugin::postInput('phase', 'save') === 'preview') {
            self::storeTemplatePreview($id, $name, $body, OSH_Plugin::postAbsint('product_id', 0), OSH_Plugin::postKey('preview_channel', 'telegram'));
        }
        $existing = $id > 0 ? OSH_Templates::get($id) : null;
        $result = OSH_Templates::save([
            'id' => $id,
            'name' => $name,
            'channel_key' => $existing && (int) $existing->is_system === 1 ? '' : $channel,
            'body' => $body,
            'is_active' => OSH_Plugin::postBool('is_active'),
        ]);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-templates', (string) ($result['error'] ?? __('ذخیره قالب ناموفق بود.', 'omniseller-hub')), 'error', $id ? ['edit' => $id] : []);
        }
        $savedId = (int) ($result['id'] ?? $id);
        delete_transient('osh_template_preview_' . get_current_user_id());
        OSH_Plugin::audit('template_saved', 'template', $savedId, ['name' => $name, 'channel' => $channel]);
        OSH_Plugin::redirect('osh-templates', __('قالب ذخیره شد.', 'omniseller-hub'), 'success', $savedId ? ['edit' => $savedId] : []);
    }

    /** Dedicated preview endpoint kept for tests and external forms. */
    public static function previewTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_preview_template');
        self::storeTemplatePreview(
            OSH_Plugin::postAbsint('id', 0),
            OSH_Plugin::postText('name'),
            OSH_Templates::sanitizeBody(OSH_Plugin::postInput('body')),
            OSH_Plugin::postAbsint('product_id', 0),
            OSH_Plugin::postKey('preview_channel', 'telegram')
        );
    }

    public static function storeTemplatePreview(int $id, string $name, string $body, int $productId, string $channel): void
    {
        if (!in_array($channel, OSH_Templates::CHANNELS, true)) {
            OSH_Plugin::redirect('osh-templates', __('کانال پیش‌نمایش نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $product = wc_get_product($productId);
        if (!$product) {
            OSH_Plugin::redirect('osh-templates', __('محصول نمونه پیدا نشد.', 'omniseller-hub'), 'error', $id ? ['edit' => $id] : []);
        }
        $template = (object) ['id' => $id, 'name' => $name, 'body' => $body, 'channel_key' => ''];
        $media = OSH_Media::mediaFor($product);
        $result = OSH_Templates::renderFitted($template, $product, $channel, ['media' => $media]);
        set_transient('osh_template_preview_' . get_current_user_id(), [
            'id' => $id,
            'name' => $name,
            'channel' => $channel,
            'product_id' => $productId,
            'text' => $result['text'],
            'warnings' => $result['warnings'],
            'omitted' => $result['omitted'],
            'length' => $result['length'],
            'limit' => $result['limit'],
            'mode' => $result['mode'],
            'ok' => $result['ok'],
            'error' => $result['error'] ?? '',
            'image' => $result['mode'] === 'photo' && !empty($media['photo']['ok']) ? (string) $media['photo']['url'] : '',
            'video' => $result['mode'] === 'video' && !empty($media['video']['ok']) ? (string) $media['video']['url'] : '',
        ], 10 * MINUTE_IN_SECONDS);
        OSH_Plugin::redirect('osh-templates', $result['ok'] ? __('پیش‌نمایش آماده است.', 'omniseller-hub') : __('پیش‌نمایش نیازمند اصلاح است.', 'omniseller-hub'), $result['ok'] ? 'success' : 'error', $id ? ['edit' => $id, 'preview' => 1] : ['preview' => 1]);
    }

    public static function deleteTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_template');
        $id = OSH_Plugin::postAbsint('id', 0);
        $result = OSH_Templates::delete($id);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-templates', (string) ($result['error'] ?? __('حذف قالب ناموفق بود.', 'omniseller-hub')), 'error');
        }
        OSH_Plugin::audit('template_deleted', 'template', $id);
        OSH_Plugin::redirect('osh-templates', __('قالب شخصی حذف شد.', 'omniseller-hub'));
    }

    public static function duplicateTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_duplicate_template');
        $id = OSH_Plugin::postAbsint('id', 0);
        $result = OSH_Templates::duplicate($id);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-templates', (string) ($result['error'] ?? __('کپی قالب ناموفق بود.', 'omniseller-hub')), 'error');
        }
        OSH_Plugin::audit('template_duplicated', 'template', (int) ($result['id'] ?? 0), ['source' => $id]);
        OSH_Plugin::redirect('osh-templates', __('نسخه شخصی قالب ساخته شد.', 'omniseller-hub'), 'success', ['edit' => (int) ($result['id'] ?? 0)]);
    }

    public static function setTemplateDefaultHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_set_template_default');
        $id = OSH_Plugin::postAbsint('id', 0);
        $channel = OSH_Plugin::postKey('channel', '');
        $result = OSH_Templates::setDefault($id, $channel);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-templates', (string) ($result['error'] ?? __('تعیین قالب پیش‌فرض ناموفق بود.', 'omniseller-hub')), 'error');
        }
        OSH_Plugin::audit('template_default_set', 'template', $id, ['channel' => $channel]);
        OSH_Plugin::redirect('osh-templates', __('قالب پیش‌فرض ', 'omniseller-hub') . ($channel === 'bale' ? __('بله', 'omniseller-hub') : __('تلگرام', 'omniseller-hub')) . __(' به‌روزرسانی شد.', 'omniseller-hub'));
    }

    public static function restoreTemplatesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_restore_templates');
        $count = OSH_Templates::restoreDefaults();
        OSH_Plugin::audit('templates_restored', 'template', 0, ['count' => $count]);
        OSH_Plugin::redirect('osh-templates', __('قالب‌های سیستمی به متن اولیه بازگشتند.', 'omniseller-hub'));
    }

    public static function saveTemplateSettings(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_template_settings');
        $cta = OSH_Plugin::postText('cta');
        update_option('osh_template_cta', $cta !== '' ? $cta : __('برای مشاهده جزئیات و ثبت سفارش، وارد سایت شوید:', 'omniseller-hub'), false);
        OSH_Plugin::audit('template_settings_saved', 'template', 0);
        OSH_Plugin::redirect('osh-templates', __('متن دعوت به خرید ذخیره شد.', 'omniseller-hub'));
    }

    public static function previewTelegram(): void
    {
        self::previewMessaging('telegram');
    }

    public static function previewBale(): void
    {
        self::previewMessaging('bale');
    }

    public static function previewMessaging(string $key): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_preview_' . $key);
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-channels', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $product = wc_get_product(OSH_Plugin::postInt('product_id', 0));
        if (!$product) {
            OSH_Plugin::redirect('osh-channels', __('محصول انتخاب‌شده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $templateId = OSH_Plugin::postAbsint('template_id', 0);
        $render = OSH_Templates::renderForProduct($product, $key, $templateId);
        $checks = self::readiness($product->get_id(), $key, $templateId);
        $ready = !empty($render['ok']);
        foreach ($checks as $check) {
            if (empty($check['ok']) && empty($check['warning'])) {
                $ready = false;
            }
        }
        $previewMedia = is_array($render['media'] ?? null) ? $render['media'] : OSH_Media::mediaFor($product);
        $previewMode = (string) ($render['mode'] ?? 'text');
        set_transient('osh_' . $key . '_preview_' . get_current_user_id(), [
            'id' => $product->get_id(),
            'name' => $product->get_name(),
            'caption' => (string) ($render['text'] ?? ''),
            'image' => $previewMode === 'photo' && !empty($previewMedia['photo']['ok']) ? (string) $previewMedia['photo']['url'] : '',
            'video' => $previewMode === 'video' && !empty($previewMedia['video']['ok']) ? (string) $previewMedia['video']['url'] : '',
            'template_id' => $templateId,
            'mode' => $previewMode,
            'length' => (int) ($render['length'] ?? 0),
            'limit' => (int) ($render['limit'] ?? OSH_Templates::CAPTION_LIMIT),
            'warnings' => (array) ($render['warnings'] ?? []),
            'omitted' => (array) ($render['omitted'] ?? []),
            'error' => (string) ($render['error'] ?? ''),
            'checks' => $checks,
            'ready' => $ready,
        ], 10 * MINUTE_IN_SECONDS);
        OSH_Plugin::redirect('osh-channels', $ready ? __('پیش‌نمایش پیام آماده است.', 'omniseller-hub') : __('پیش‌نمایش آماده است، اما چند مورد باید اصلاح شود.', 'omniseller-hub'));
    }

    public static function saveTelegram(): void
    {
        self::saveMessagingChannel('telegram');
    }

    public static function saveBale(): void
    {
        self::saveMessagingChannel('bale');
    }

    public static function saveMessagingChannel(string $key): void
    {
        $connector = OSH_Connector_Registry::get($key);
        OSH_Plugin::guard('osh_nonce', 'osh_save_' . $key);
        $existing = OSH_Plugin::channel($key);
        $settings = $existing ? (json_decode((string) $existing->settings, true) ?: []) : [];
        $oldRawToken = (string) ($settings['token'] ?? '');
        $oldToken = OSH_Plugin::channelToken($key);
        $oldChat = (string) ($settings['chat_id'] ?? '');
        $legacySecretRemoved = false;
        if ($oldRawToken !== '' && $oldToken === '') {
            // Never keep a legacy plaintext or undecryptable secret in settings.
            unset($settings['token']);
            $legacySecretRemoved = true;
        }
        $credentialsChanged = $legacySecretRemoved;
        $token = OSH_Plugin::postText('token');
        if ($token !== '') {
            $encrypted = OSH_Plugin::encrypt($token);
            if ($encrypted === '') {
                OSH_Plugin::redirect('osh-channels', __('ذخیرهٔ امن توکن ممکن نیست؛ کلید امنیتی سایت تنظیم نشده یا افزونهٔ رمزنگاری در دسترس نیست.', 'omniseller-hub'), 'error');
            }
            $credentialsChanged = $credentialsChanged || !hash_equals($oldToken, $token);
            $settings['token'] = $encrypted;
        }
        $newChat = OSH_Plugin::postText('chat_id');
        $credentialsChanged = $credentialsChanged || $newChat !== $oldChat;
        $settings['chat_id'] = $newChat;
        $stockAction = OSH_Plugin::postKey('stock_action', 'update');
        $settings['stock_action'] = in_array($stockAction, ['update', 'unpublish'], true) ? $stockAction : 'update';
        // Only a changed token or destination invalidates earlier verification proof.
        if ($credentialsChanged) {
            delete_option('osh_' . $key . '_verification');
        }
        $hasValidToken = $token !== '' || ($oldToken !== '' && isset($settings['token']));
        OSH_Plugin::updateChannel($key, $settings, $hasValidToken ? 'active' : 'inactive');
        OSH_Plugin::audit($key . '_saved', 'channel', 0, ['channel' => $key, 'has_token' => !empty($settings['token']), 'has_chat_id' => $settings['chat_id'] !== '', 'stock_action' => $settings['stock_action']]);
        OSH_Plugin::redirect('osh-channels', __('تنظیمات ', 'omniseller-hub') . ($connector ? $connector->label() : $key) . __(' ذخیره شد.', 'omniseller-hub'));
    }

    public static function testTelegram(): void
    {
        self::testMessagingChannel('telegram');
    }

    public static function testBale(): void
    {
        self::testMessagingChannel('bale');
    }

    public static function testMessagingChannel(string $key): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_test_' . $key);
        $connector = OSH_Connector_Registry::get($key);
        $label = $connector ? $connector->label() : $key;
        $result = $connector ? $connector->test() : ['ok' => false, 'error' => __('کانکتور ', 'omniseller-hub') . $label . __(' ثبت نشده است.', 'omniseller-hub')];
        $ok = !empty($result['ok']);
        OSH_Plugin::audit($key . '_test', 'channel', 0, ['channel' => $key, 'ok' => $ok, 'status' => $ok ? 'verified' : 'failed', 'detail' => $ok ? ($result['detail'] ?? '') : ($result['error'] ?? '')]);
        OSH_Plugin::redirect('osh-channels', $ok ? ($result['detail'] ?? __('اتصال ', 'omniseller-hub') . $label . __(' تأیید شد.', 'omniseller-hub')) : __('اتصال ', 'omniseller-hub') . $label . __(' ناموفق: ', 'omniseller-hub') . ($result['error'] ?? __('خطای نامشخص', 'omniseller-hub')), $ok ? 'success' : 'error');
    }

    public static function publishTelegram(): void
    {
        self::publishMessagingChannel('telegram');
    }

    public static function publishBale(): void
    {
        self::publishMessagingChannel('bale');
    }

    public static function publishMessagingChannel(string $key): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_publish_' . $key);
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-channels', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $connector = OSH_Connector_Registry::get($key);
        $label = $connector ? $connector->label() : $key;
        $status = $connector ? $connector->status() : ['configured' => false];
        $product = wc_get_product(OSH_Plugin::postInt('product_id', 0));
        if (empty($status['configured'])) {
            OSH_Plugin::audit('channel_publish_failed', 'channel', 0, ['channel' => $key, 'phase' => 'validation', 'error' => 'not_configured']);
            OSH_Plugin::redirect('osh-channels', __('توکن یا کانال مقصد ', 'omniseller-hub') . $label . __(' تنظیم نشده است (غیرفعال).', 'omniseller-hub'), 'error');
        }
        if (!$product) {
            OSH_Plugin::audit('channel_publish_failed', 'channel', 0, ['channel' => $key, 'phase' => 'validation', 'error' => 'product_not_found']);
            OSH_Plugin::redirect('osh-channels', __('محصولی برای انتشار پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $gate = self::publishGate($key, $product->get_id());
        if (empty($gate['ok'])) {
            $phase = ($gate['code'] ?? '') === 'already_published' ? 'duplicate' : 'validation';
            OSH_Plugin::audit('channel_publish_failed', 'product', $product->get_id(), ['channel' => $key, 'product_id' => $product->get_id(), 'phase' => $phase, 'error' => (string) ($gate['code'] ?? 'blocked')]);
            OSH_Plugin::redirect('osh-channels', (string) ($gate['reason'] ?? __('انتشار انجام نشد.', 'omniseller-hub')), 'error');
        }
        $templateId = OSH_Plugin::postAbsint('template_id', 0);
        $caption = OSH_Templates::sanitizeBody(OSH_Plugin::postInput('caption'));
        if ($caption !== '' && !preg_match('#https?://#iu', $caption)) {
            OSH_Plugin::audit('channel_publish_failed', 'product', $product->get_id(), ['channel' => $key, 'product_id' => $product->get_id(), 'phase' => 'validation', 'error' => 'missing_purchase_link']);
            OSH_Plugin::redirect('osh-channels', __('متن نهایی لینک خرید ندارد؛ انتشار متوقف شد.', 'omniseller-hub'), 'error');
        }
        $check = self::canPublish($product->get_id(), $key, $caption === '', $templateId);
        if (!$check['ok']) {
            OSH_Plugin::audit('channel_publish_failed', 'product', $product->get_id(), ['channel' => $key, 'product_id' => $product->get_id(), 'phase' => 'readiness', 'error' => (string) ($check['reason'] ?? '')]);
            OSH_Plugin::redirect('osh-channels', __('انتشار انجام نشد: ', 'omniseller-hub') . $check['reason'], 'error');
        }
        if ($caption !== '') {
            $rendered = OSH_Templates::renderForProduct($product, $key, $templateId, $caption);
            if (empty($rendered['ok'])) {
                OSH_Plugin::audit('channel_publish_failed', 'product', $product->get_id(), ['channel' => $key, 'product_id' => $product->get_id(), 'phase' => 'template', 'error' => (string) ($rendered['error'] ?? __('متن نهایی معتبر نیست.', 'omniseller-hub'))]);
                OSH_Plugin::redirect('osh-channels', __('انتشار انجام نشد: ', 'omniseller-hub') . (string) ($rendered['error'] ?? __('متن نهایی معتبر نیست.', 'omniseller-hub')), 'error');
            }
        }
        if (OSH_Plugin::postBool('remove_override')) {
            delete_post_meta($product->get_id(), '_osh_caption_' . $key);
        } elseif (OSH_Plugin::postBool('save_override') && $caption !== '') {
            update_post_meta($product->get_id(), '_osh_caption_' . $key, $caption);
        }
        if ($templateId > 0) {
            update_post_meta($product->get_id(), '_osh_template_' . $key, $templateId);
        } elseif (OSH_Plugin::postHas('template_id')) {
            delete_post_meta($product->get_id(), '_osh_template_' . $key);
        }
        $payload = ['product_id' => $product->get_id(), 'template_id' => $templateId];
        if ($caption !== '') {
            $payload['caption'] = $caption;
        }
        // Record queued before enqueueing so a fast worker result is never overwritten.
        OSH_Channel_State::record($product->get_id(), 0, $key, 'queued', ['fingerprint' => OSH_Channel_State::fingerprint($product, $key)]);
        $jobId = OSH_Queue::enqueue($key, 'publish_product', $payload, 'publish:' . $key . ':' . $product->get_id());
        if ($jobId < 1) {
            OSH_Channel_State::record($product->get_id(), 0, $key, 'failed', ['remote_id' => '', 'error' => __('ثبت انتشار در صف ناموفق بود.', 'omniseller-hub')]);
            OSH_Plugin::audit('channel_publish_failed', 'product', $product->get_id(), ['channel' => $key, 'product_id' => $product->get_id(), 'phase' => 'queue', 'error' => 'enqueue_failed']);
            OSH_Plugin::redirect('osh-channels', __('ثبت انتشار در صف ناموفق بود؛ دوباره تلاش کنید.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit($key . '_publish_queued', 'product', $product->get_id(), ['channel' => $key, 'product_id' => $product->get_id(), 'job' => $jobId, 'template_id' => $templateId, 'manual_caption' => $caption !== '']);
        OSH_Plugin::redirect('osh-channels', __('انتشار محصول در ', 'omniseller-hub') . $label . __(' در صف قرار گرفت (شناسه ', 'omniseller-hub') . $jobId . ').');
    }

    /**
     * Pre-enqueue publish gate: connection must be verified and a product that
     * is already published to this destination must not be sent a second time.
     *
     * @return array{ok:bool, code:string, reason:string}
     */
    public static function publishGate(string $key, int $productId): array
    {
        global $wpdb;
        $connector = OSH_Connector_Registry::get($key);
        $label = $connector ? $connector->label() : $key;
        $status = $connector ? $connector->status() : ['configured' => false, 'verified' => false];
        if (empty($status['configured'])) {
            return ['ok' => false, 'code' => 'not_configured', 'reason' => __('توکن یا کانال مقصد ', 'omniseller-hub') . $label . __(' تنظیم نشده است (غیرفعال).', 'omniseller-hub')];
        }
        if (empty($status['verified'])) {
            return ['ok' => false, 'code' => 'not_verified', 'reason' => __('اتصال و دسترسی ', 'omniseller-hub') . $label . __(' هنوز با «آزمایش اتصال و دسترسی کانال» تأیید نشده است؛ تا تأیید اتصال، انتشار مجاز نیست.', 'omniseller-hub')];
        }
        if ($productId > 0) {
            $operationKeys = [
                'publish:' . $key . ':' . $productId,
                'sync:' . $key . ':' . $productId,
                'unpublish:' . $key . ':' . $productId,
            ];
            $jobsTable = OSH_Plugin::table('jobs');
            $stateTable = OSH_Plugin::table('channel_product_state');
            $gateArgs = array_merge([$key], $operationKeys, [$productId, $key]);
            $unresolvedJob = $wpdb->get_var($wpdb->prepare(
                "SELECT j.id FROM {$jobsTable} j WHERE j.channel_key = %s AND j.dedupe_key IN (%s, %s, %s) AND (j.status IN ('pending','running','unknown') OR (j.status = 'done' AND j.active_dedupe_key = j.dedupe_key AND NOT EXISTS (SELECT 1 FROM {$stateTable} s WHERE s.product_id = %d AND s.variation_id = 0 AND s.channel_key = %s AND ((j.action IN ('publish_product','sync_product') AND s.state = 'published') OR (j.action = 'unpublish_product' AND s.state = 'unpublished'))))) LIMIT 1",
                ...$gateArgs
            ));
            if ($unresolvedJob) {
                return ['ok' => false, 'code' => 'publish_pending_or_unknown', 'reason' => sprintf(
                    __('انتشار این محصول در %s در صف است یا نتیجه ارسال قبلی نامشخص است؛ تا تعیین وضعیت یا تطبیق، ارسال دوباره مجاز نیست.', 'omniseller-hub'),
                    $label
                )];
            }
        }
        $state = $productId > 0 ? OSH_Channel_State::get($productId, 0, $key) : null;
        if ($state) {
            $stateName = (string) $state->state;
            $remoteId = trim((string) $state->remote_id);
            // A previously published remote message may still exist even when the
            // latest sync/unpublish job overwrote the state to queued/unknown/failed
            // (for example after HTTP 429 or a timeout). Any surviving remote_id
            // must block a second publish until the operator reconciles/removes it.
            if ($stateName === 'published' || ($remoteId !== '' && $stateName !== 'unpublished')) {
                return ['ok' => false, 'code' => 'already_published', 'reason' => sprintf(
                    __('این محصول از قبل در %1$s منتشر شده یا پیام قبلی آن هنوز در کانال باقی است%2$s؛ برای ویرایش از همگام‌سازی استفاده کن یا ابتدا پیام قبلی را بردار/تطبیق بده.', 'omniseller-hub'),
                    $label,
                    $remoteId !== '' ? ' (' . __('شناسه پیام', 'omniseller-hub') . ' ' . $remoteId . ')' : ''
                )];
            }
            $blockedState = $stateName === 'unknown';
            if ($stateName === 'queued') {
                $activeStateJobs = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$jobsTable} WHERE channel_key = %s AND status IN ('pending','running','unknown') AND dedupe_key IN (%s, %s, %s)",
                    $key,
                    'publish:' . $key . ':' . $productId,
                    'sync:' . $key . ':' . $productId,
                    'unpublish:' . $key . ':' . $productId
                ));
                $blockedState = $activeStateJobs > 0;
            }
            if ($blockedState) {
                return ['ok' => false, 'code' => 'publish_pending_or_unknown', 'reason' => sprintf(
                    __('انتشار این محصول در %s در صف است یا نتیجه ارسال قبلی نامشخص است؛ تا تعیین وضعیت یا تطبیق، ارسال دوباره مجاز نیست.', 'omniseller-hub'),
                    $label
                )];
            }
        }
        return ['ok' => true, 'code' => '', 'reason' => ''];
    }

    /** Is a product really publishable to a channel (price exists and is valid)? */
    public static function canPublish(int $productId, string $channel, bool $checkTemplate = true, int $templateId = 0): array
    {
        global $wpdb;
        $product = wc_get_product($productId);
        if (!$product) {
            return ['ok' => false, 'reason' => __('محصول وجود ندارد', 'omniseller-hub')];
        }
        if ($product->get_status() !== 'publish') {
            return ['ok' => false, 'reason' => __('محصول در وضعیت «', 'omniseller-hub') . OSH_Plugin::productStatusLabel((string) $product->get_status()) . __('» است و فقط محصول منتشرشده قابل انتشار است', 'omniseller-hub')];
        }
        if (!get_permalink($productId)) {
            return ['ok' => false, 'reason' => __('لینک مستقیم محصول معتبر نیست', 'omniseller-hub')];
        }
        if (OSH_Tracking::publicLink($product, $channel) === '') {
            return ['ok' => false, 'reason' => __('نشانی عمومی محصول معتبر نیست؛ در محیط واقعی بدون نشانی عمومی قابل انتشار، ارسال متوقف می‌شود.', 'omniseller-hub')];
        }
        if (!$product->is_in_stock()) {
            return ['ok' => false, 'reason' => __('محصول ناموجود است؛ ابتدا موجودی را ثبت کنید.', 'omniseller-hub')];
        }
        $channelState = OSH_Channel_State::get($productId, 0, $channel);
        if ($channelState && $channelState->state === 'blocked') {
            return ['ok' => false, 'reason' => __('انتشار در این کانال توسط قاعده خودکار مسدود شده است؛ قیمت‌ها حفظ شده‌اند.', 'omniseller-hub')];
        }
        $priceInfo = OSH_Admin_Products::effectivePriceInfo($product, $channel);
        if (empty($priceInfo['ok'])) {
            $reason = (string) ($priceInfo['reason'] ?? '');
            return ['ok' => false, 'reason' => $reason !== '' ? $reason : __('قیمت مؤثر سایت یا قیمت کانال برای این محصول تنظیم نشده است', 'omniseller-hub')];
        }
        $templateCheck = $checkTemplate ? self::templateCheck($product, $channel, $templateId) : ['ok' => true];
        if (!$templateCheck['ok']) {
            return $templateCheck;
        }
        if ($product->is_type('variable')) {
            return [
                'ok' => true,
                'reason' => sprintf(__('%d تنوع قیمت معتبر دارند', 'omniseller-hub'), count($product->get_children())),
                'source' => (string) $priceInfo['source'],
                'price_source' => (string) $priceInfo['label'],
            ];
        }
        return [
            'ok' => true,
            'reason' => __('آماده انتشار', 'omniseller-hub'),
            'source' => (string) $priceInfo['source'],
            'price_source' => (string) $priceInfo['label'],
        ];
    }

    /** The rendered template must be valid and fit the real channel limit. */
    public static function templateCheck($product, string $channel, int $templateId = 0): array
    {
        $render = OSH_Templates::renderForProduct($product, $channel, $templateId);
        if (!empty($render['ok'])) {
            if (!preg_match('#https?://#iu', (string) $render['text'])) {
                return ['ok' => false, 'reason' => __('قالب پیام لینک مستقیم محصول ندارد؛ هر پیام باید به صفحه محصول وصل شود.', 'omniseller-hub')];
            }
            if (OSH_Tracking::publicLink($product, $channel) === '') {
                return ['ok' => false, 'reason' => __('نشانی عمومی محصول معتبر نیست؛ بدون نشانی عمومی قابل انتشار، ارسال متوقف می‌شود.', 'omniseller-hub')];
            }
            return ['ok' => true, 'reason' => __('قالب آماده است', 'omniseller-hub')];
        }
        $detail = (string) ($render['error'] ?? '');
        if ($detail === '' && !empty($render['warnings'])) {
            $detail = implode(' ', (array) $render['warnings']);
        }
        return ['ok' => false, 'reason' => __('قالب پیام معتبر نیست: ', 'omniseller-hub') . ($detail !== '' ? $detail : __('متن خالی است', 'omniseller-hub'))];
    }

    /**
     * Human-readable pre-publish checks. Warnings do not block; failures do.
     *
     * @return array<int, array{key:string, ok:bool, warning:bool, label:string}>
     */
    public static function readiness(int $productId, string $channel, int $templateId = 0): array
    {
        $product = wc_get_product($productId);
        if (!$product) {
            return [['key' => 'product', 'ok' => false, 'warning' => false, 'label' => __('محصول پیدا نشد', 'omniseller-hub')]];
        }
        $priceInfo = OSH_Admin_Products::effectivePriceInfo($product, $channel);
        $price = !empty($priceInfo['ok']) ? (string) $priceInfo['formatted'] . ' · ' . (string) $priceInfo['label'] : __('قیمت معتبر تنظیم نشده', 'omniseller-hub');
        $publicLink = OSH_Tracking::publicLink($product, $channel);
        $render = OSH_Templates::renderForProduct($product, $channel, $templateId);
        $media = is_array($render['media'] ?? null) ? $render['media'] : OSH_Media::mediaFor($product);
        $mode = (string) ($media['mode'] ?? 'text');
        $mediaLabel = match ($mode) {
            'video' => __('ویدیو محصول + کپشن', 'omniseller-hub'),
            'photo' => __('تصویر محصول (JPG/PNG/WebP) + کپشن', 'omniseller-hub'),
            default => __('بدون عکس یا ویدیوی قابل ارسال؛ پیام متنی ارسال می‌شود', 'omniseller-hub'),
        };
        $checks = [
            ['key' => 'status', 'ok' => $product->get_status() === 'publish', 'warning' => false, 'label' => __('وضعیت محصول: ', 'omniseller-hub') . OSH_Plugin::productStatusLabel((string) $product->get_status())],
            ['key' => 'price', 'ok' => !empty($priceInfo['ok']), 'warning' => false, 'label' => __('قیمت انتشار: ', 'omniseller-hub') . $price . (!empty($priceInfo['reason']) ? ' — ' . (string) $priceInfo['reason'] : '')],
            ['key' => 'stock', 'ok' => $product->is_in_stock(), 'warning' => false, 'label' => $product->is_in_stock() ? __('موجودی: موجود', 'omniseller-hub') : __('موجودی: ناموجود', 'omniseller-hub')],
            ['key' => 'link', 'ok' => $publicLink !== '', 'warning' => false, 'label' => $publicLink !== '' ? __('لینک عمومی محصول معتبر است', 'omniseller-hub') : __('نشانی عمومی محصول معتبر نیست (نشانی محلی فقط با تنظیمات آزمون صریح مجاز است)', 'omniseller-hub')],
            ['key' => 'image', 'ok' => $mode !== 'text', 'warning' => true, 'label' => __('رسانه پیام: ', 'omniseller-hub') . $mediaLabel],
        ];
        foreach ((array) ($media['warnings'] ?? []) as $mediaWarning) {
            $checks[] = ['key' => 'media_warning', 'ok' => false, 'warning' => true, 'label' => (string) $mediaWarning];
        }
        $checks[] = ['key' => 'template', 'ok' => !empty($render['ok']), 'warning' => false, 'label' => !empty($render['ok']) ? __('قالب پیام (', 'omniseller-hub') . $render['length'] . '/' . $render['limit'] . __(' کاراکتر · ', 'omniseller-hub') . OSH_Media::modeLabel($mode) . ')' : __('قالب پیام: ', 'omniseller-hub') . (string) ($render['error'] ?? implode(' ', (array) $render['warnings']))];
        $publish = self::canPublish($productId, $channel, true, $templateId);
        if (!$publish['ok'] && $publish['reason'] !== __('آماده انتشار', 'omniseller-hub')) {
            $checks[] = ['key' => 'publish', 'ok' => false, 'warning' => false, 'label' => $publish['reason']];
        }
        return $checks;
    }
}
