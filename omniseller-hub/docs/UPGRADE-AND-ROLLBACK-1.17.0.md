# ارتقا و بازگشت پایگاه داده — نسخهٔ 1.17.0

این نوشته تفاوت نسخهٔ افزونه و نسخهٔ اسکیمای پایگاه داده، migrationهای نسخهٔ 1.17.0 و روش امن بازگشت (rollback) را مشخص می‌کند.

## ۱) تفکیک نسخهٔ افزونه و نسخهٔ اسکیمای پایگاه داده

| مورد | محل ذخیره | مقدار فعلی |
|---|---|---|
| نسخهٔ انتشار افزونه | هدر `omniseller-hub.php` و ثابت `OSH_VERSION` | `1.17.0` |
| نسخهٔ اسکیمای پایگاه داده | `OSH_Upgrades::SCHEMA_VERSION` و option `osh_db_version` | `1.16.0` |
| نسخهٔ پایدار قبلی | Tag `v1.16.4` (دست‌نخورده) | افزونه `1.16.4` / اسکیما `1.14.0` |

`OSH_Upgrades::VERSION` به‌عنوان alias سازگاری با کدها/تست‌های قبلی باقی مانده و برابر `SCHEMA_VERSION` است. نسخهٔ افزونه دیگر به‌عنوان نسخهٔ اسکیما استفاده نمی‌شود.

## ۲) Migrationهای نسخهٔ 1.17.0

ارتقا با `OSH_Upgrades::ensure()` و `dbDelta` انجام می‌شود و idempotent است. هیچ جدول موجودی حذف یا بازنویسی نمی‌شود.

| نسخهٔ اسکیما | گام | تغییر |
|---|---|---|
| `1.15.0` | `campaignAnnouncements` | ساخت جدول‌های `wp_osh_campaign_announcements` و `wp_osh_campaign_announcement_parts` + ایندکس یکتای `announcement_part (announcement_id, channel_key, part_no)` |
| `1.16.0` | `announcementLinks` | افزودن ستون `link_mode` به `wp_osh_campaign_announcements` و ستون `buttons` به `wp_osh_campaign_announcement_parts` |

جدول‌های محصول، سفارش (`wp_wc_orders` در HPOS)، تنظیمات و سایر جدول‌های موجود تغییر نمی‌کنند. در صورت شکست یک گام، `osh_upgrade_failure` ثبت می‌شود و نسخهٔ قبلی باقی می‌ماند.

## ۳) بازگشت (Rollback) با تأیید صریح

بازگشت اسکیما یک عملیات بازیابی مخرب (فقط نسبت به داده‌های جدید اطلاعیهٔ کمپین) است. **قبل از اجرا الزاماً از دیتابیس و پوشهٔ افزونه بکاپ بگیرید.**

روش برنامه:

```php
// بدون تأیید صریح: اجرا نمی‌شود و needs_confirmation برمی‌گرداند.
$r = OSH_Upgrades::rollbackSchema('1.14.0', false);

// با تأیید صریح: جدول‌های جدید را حذف و osh_db_version را به 1.14.0 برمی‌گرداند.
$r = OSH_Upgrades::rollbackSchema('1.14.0', true);

// بازگشت جزئی به اسکیمای 1.15.0: فقط ستون‌های link_mode و buttons حذف می‌شوند.
$r = OSH_Upgrades::rollbackSchema('1.15.0', true);
```

نکات:
- `rollbackSchema('1.14.0', true)` فقط `wp_osh_campaign_announcement_parts` و `wp_osh_campaign_announcements` را حذف می‌کند و `osh_db_version` را به `1.14.0` می‌گذارد (نسخهٔ دیتابیس ناسازگار باقی نمی‌ماند).
- داده‌های محصول، سفارش، کمپین‌های قبلی، قالب‌ها و تنظیمات دست‌نخورده می‌مانند.
- optionهای جدید (`osh_auto_publish_new_telegram`، `osh_auto_publish_new_bale`، `osh_allow_private_links`، `osh_campaign_announcement_policy`) حذف نمی‌شوند تا تنظیمات کاربر از دست نرود؛ در نسخهٔ 1.16.4 نادیده گرفته می‌شوند. در صورت تمایل می‌توانید آن‌ها را جداگانه حذف کنید.
- **بلافاصله پس از rollback اسکیما، فایل‌های افزونه را نیز به نسخهٔ 1.16.4 برگردانید**؛ وگرنه در درخواست بعدی، افزونهٔ 1.17.0 دوباره ارتقا را اجرا می‌کند.
- بازگشت کامل‌تر همان بازیابی بکاپ دیتابیس و افزونه است که در ادامه آمده است.

### دستور نمونهٔ کامل (روی محیط QA

```bash
WP="wp --path=/path/to/qa/wp --allow-root"

# 1) بکاپ قبل از هر تغییر
mysqldump -h 127.0.0.1 -P 3307 -u root --single-transaction --quick osh_qa_1319 | gzip > db-backup.sql.gz
tar czf plugin-backup.tar.gz -C wp/wp-content/plugins omniseller-hub

# 2) بدون تأیید → رد می‌شود (needs_confirmation)
$WP eval 'var_export(OSH_Upgrades::rollbackSchema("1.14.0", false));'

# 3) بازگشت با تأیید صریح
$WP eval 'var_export(OSH_Upgrades::rollbackSchema("1.14.0", true));'

# 4) بلافاصله فایل‌های افزونه را به نسخهٔ قبلی برگردانید
rm -rf wp/wp-content/plugins/omniseller-hub
tar xzf plugin-backup.tar.gz -C wp/wp-content/plugins

# 5) بررسی سلامت
$WP eval 'echo "plugin=".OSH_VERSION." schema=".get_option("osh_db_version");'
```

### بازیابی کامل از بکاپ دیتابیس

```bash
gzip -dc db-backup.sql.gz | mysql -h 127.0.0.1 -P 3307 -u root osh_qa_1319
rm -rf wp/wp-content/plugins/omniseller-hub
tar xzf plugin-backup.tar.gz -C wp/wp-content/plugins
```

## ۴) تست بازگشت روی کپی ایزولهٔ محیط QA

این تست روی کپی جداگانه (`runtime/rollback-qa`، آدرس `http://127.0.0.1:8096`، دیتابیس جداگانه `osh_qa_rollback`) اجرا شد و به Jungle QA یا سایت اصلی دست نزد:

1. نصب نسخهٔ پایدار 1.16.4 (از backup رسمی) → `plugin=1.16.4`, `schema=1.14.0`, جدول‌های اطلاعیه `0`.
2. ایجاد دادهٔ آزمایشی:
   - محصول `OSH ROLLBACK TEST PRODUCT`، قیمت `200000`، موجودی `7`.
   - سفارش HPOS شماره `11` با ۲ عدد از محصول، جمع `400000.00`.
   - تنظیم `osh_template_cta = ROLLBACK_SETTING_MARKER`.
3. ارتقا به کد 1.17.0 → `plugin=1.17.0`, `schema=1.16.0`, `new_tables=2`، یک ردیف اطلاعیه/بخش آزمایشی با `link_mode=site`؛ محصول، سفارش و تنظیم سالم.
4. درخواست بازگشت بدون تأیید:
   `ok=0 needs_confirmation=1 schema=1.16.0 announcement_tables=2`
5. درخواست بازگشت با تأیید صریح:
   `ok=1 from=1.16.0 to=1.14.0 schema=1.14.0 announcement_tables=0 campaigns_table=1`
6. بازگرداندن فایل‌های افزونه به 1.16.4 و بررسی در پروسهٔ جدید:
   `plugin=1.16.4 schema=1.14.0 product_id=10 product_price=200000 hpos_orders=1 order_11_total=400000.00 setting=ROLLBACK_SETTING_MARKER announcement_tables=0`

این تست عملاً اثبات می‌کند:
- rollback بدون تأیید صریح اجرا نمی‌شود؛
- rollback نسخهٔ دیتابیس را هم‌راستا می‌کند؛
- داده‌های محصول، سفارش و تنظیمات از بین نمی‌روند؛
- عملیات روی یک کپی ایزوله انجام شده و محیط اصلی QA دست‌نخورده است.
