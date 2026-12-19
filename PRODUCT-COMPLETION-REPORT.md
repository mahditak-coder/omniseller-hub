# گزارش تکمیل محصول — i18n، ماژول‌سازی و Audit

- **تاریخ:** 2026-12-19
- **شاخه:** `feature/product-completion` (مبنا: `main` در `f179bad`)
- **نسخه افزونه/اسکیما:** `1.15.0` / `1.13.0` (بدون تغییر اسکیما یا Migration؛ سازگاری داده‌های ذخیره‌شده حفظ شد)
- **محدوده:** تکمیل i18n فارسی/انگلیسی، بازآرایی معماری فایل اصلی به هماهنگ‌کننده + ماژول‌های مستقل، و تکمیل Audit رویدادهای کانال/وضعیت/صف + نمای مشاهده در گزارش‌ها.
- **وضعیت:** کد و تست‌ها محلی PASS؛ تغییرات روی شاخه مستقل commit و Push شده و Pull Request به `main` ایجاد می‌شود. هیچ Deploy/Release/تغییر Production انجام نشد.

## ۱. فایل‌های ایجاد یا اصلاح‌شده

### فایل‌های جدید (ماژول‌ها و تست‌ها/ترجمه)
- `omniseller-hub/includes/class-osh-admin-ui.php` — پوسته، منو، داشبورد، تنظیمات عمومی/زبان، راهنما و اعلان‌ها.
- `omniseller-hub/includes/class-osh-admin-products.php` — قیمت‌گذاری، رسانه محصول، موجودی، انتخابگرها، Batchها و قواعد قیمت کانال.
- `omniseller-hub/includes/class-osh-admin-campaigns.php` — کمپین‌ها، زمان‌بندی/Catch-up و نمایش فروشگاهی.
- `omniseller-hub/includes/class-osh-admin-reports.php` — گزارش‌ها، تاریخچه قیمت، CSV و نمای Audit.
- `omniseller-hub/includes/class-osh-admin-channels.php` — کانال‌ها، قالب‌ها، پیش‌نمایش/انتشار/آزمایش اتصال.
- `omniseller-hub/includes/class-osh-admin-operations.php` — سفارش‌ها، اتوماسیون و بررسی/تعمیر.
- `omniseller-hub/includes/class-osh-queue.php` — صف پایدار، Retry، تطبیق، بازیابی، لغو و Taskها.
- `omniseller-hub/languages/omniseller-hub-en_US.po` و `.mo` — ترجمه کامل انگلیسی.
- `omniseller-hub/tests/integration/test-audit.php` — تست Audit/پاک‌سازی/رویدادها/نمای Audit.
- `omniseller-hub/tests/i18n-shim.php` — Stubهای i18n برای تست‌های legacy CLI.
- `tests/phpunit/unit/I18nTest.php`، `ArchitectureRefactorTest.php`، `AuditMetadataTest.php`.

### فایل‌های اصلاح‌شده (اصلی)
- `omniseller-hub/omniseller-hub.php` — کاهش به هماهنگ‌کننده/ثبت هوک/اسکیما/helperها + wrapperهای عمومی؛ افزودن بارگذاری زبان مستقل، `sanitizeAuditDetails`، برچسب‌های Audit.
- `omniseller-hub/includes/class-osh-channel-state.php` — ثبت `channel_state_changed` در تغییر واقعی وضعیت.
- `omniseller-hub/languages/omniseller-hub.pot` — به‌روزرسانی کامل قالب ترجمه.
- `omniseller-hub/assets/admin.js` و `admin.css` — انتقال رشته‌های JS به `OSH_L10N` و استایل جهت LTR انگلیسی.
- کلاس‌های `includes/class-osh-*.php` — پوشش gettext رشته‌های ثابت + پاک‌سازی/تصحیح نقش‌ها؛ `class-osh-utils.php` (ماه‌های جلالی به متد ترجمه‌پذیر)، `class-osh-operations.php` (`statuses()`), `class-osh-orders.php` (`labels()`/`label()`), `class-osh-upgrades.php` (پیام SQL با gettext).
- `README.md`، `omniseller-hub/docs/ARCHITECTURE.md`، `DEVELOPER.md`، `KNOWN_LIMITATIONS.md`، `TESTING.md`، `USER-GUIDE.md` و `TEST_COVERAGE.md`.
- تست‌های به‌روزشده برای مسیر ماژول‌های جدید: `test-completion.php`، `test-phase7b.php`، `test-remediation-misc.php`، `test-remediation-queries.php`، `test-security.php`، `SecurityAccessTest.php`، `UiDesignSystemTest.php`، `PerformanceMetadataTest.php`، `PackagingAndReleaseTest.php`، `I18nTest.php`، `run-integration.sh`، `bootstrap-unit.php` و تست‌های legacy که helper i18n لازم داشتند.

## ۲. تعداد رشته‌ها و وضعیت ترجمه

- **POT نهایی:** `1207` رشته یکتا (از `52` رشته در نسخه قبل؛ `1155` رشته جدید وارد سیستم ترجمه شد).
- **پوشش gettext:** همه رشته‌های ثابت فارسی در PHP runtime (فایل اصلی و `includes/*.php`)، HTML قالب‌ها و JavaScript به `__()`/`esc_html__()`/`esc_attr__()` متصل شدند؛ تست `I18nTest` نبود رشته فارسی خارج از gettext در PHP و نبود متن فارسی ثابت در `admin.js` را بررسی می‌کند.
- **فارسی:** زبان منبع و پیش‌فرض (`fa_IR`، RTL، `lang="fa"`)؛ همه متن‌های فارسی قبلی حفظ شده‌اند.
- **انگلیسی:** ترجمه کامل `1207/1207` رشته در `omniseller-hub-en_US.po` و `.mo`؛ هیچ رشته فارسی در msgstrها باقی نمانده و متغیرها/تگ‌های HTML/ایموجی‌ها حفظ شده‌اند.
- **استقلال زبان:** گزینه `osh_locale` در «تنظیمات → عمومی» و فیلتر `osh_plugin_locale` (پیش‌فرض `fa_IR`, گزینه `en_US`)؛ زبان افزونه به زبان سایت وابسته نیست. جهت `rtl`/`ltr` و `lang` بر اساس زبان افزونه تنظیم می‌شود و رندر انگلیسی (`dir="ltr" lang="en-US"`) و فارسی (`dir="rtl" lang="fa"`) محلی بررسی شد.
- **سایر زبان‌ها:** ارائه نشده و تست نشده‌اند؛ `readme.txt` همچنان فارسی است.

## ۳. کاهش فایل اصلی و ماژول‌های استخراج‌شده

- `omniseller-hub.php` از **6,143 خط** (پس از i18n و پیش از بازآرایی) به **1,871 خط** کاهش یافت؛ حدود **69.5٪ کوچک‌تر** (نسبت به 6,073 خط نسخه 1.15.0 اولیه نیز ~69.2٪ کمتر).
- **7 کلاس مستقل** استخراج شد و **139 متد** به آن‌ها منتقل شد (به‌علاوه 1 helper جدید Audit در `OSH_Queue`؛ مجموع 140 متد در ماژول‌ها) و wrapperهای نازک عمومی روی `OSH_Plugin` برای حفظ API/هوک‌ها باقی ماند:
  1. `OSH_Admin_UI` — 13 متد
  2. `OSH_Admin_Products` — 35 متد
  3. `OSH_Admin_Campaigns` — 16 متد
  4. `OSH_Admin_Reports` — 7 متد
  5. `OSH_Admin_Channels` — 26 متد
  6. `OSH_Admin_Operations` — 24 متد
  7. `OSH_Queue` — 18 متد منتقل‌شده + 1 متد جدید `auditChannelOutcome`
- قرارداد `OSH_Connector_Contract`/`OSH_Messaging_Connector`/`OSH_Connector_Registry` و نام هوک‌ها/اکشن‌ها/فیلترها و امضای متدهای عمومی حفظ شد. هر `admin_post_osh_*` همچنان در wrapper خود `guard()` مستقیم یا از طریق helper محافظت‌شده دارد.

## ۴. رویدادهای Audit اضافه/تکمیل‌شده

- `channel_published` — انتشار موفق با `channel`, `product_id`, `variation_id`, `job`, `remote_id`, `remote_kind`, `template_id`, `media_fallback`.
- `channel_publish_failed` — خطای انتشار نهایی یا رد اعتبارسنجی/آماده‌بودن با `channel`, `product_id`, `phase`, `error` پاک‌سازی‌شده.
- `channel_synced` / `channel_sync_failed` — نتیجه نهایی همگام‌سازی/ویرایش پیام با محصول/کانال/خطا.
- `channel_message_deleted` / `channel_message_delete_failed` — نتیجه نهایی حذف/برداشتن پیام.
- `channel_state_changed` — فقط در تغییر واقعی وضعیت محصول/کانال (`from`/`to`) و نه تکرار همان وضعیت.
- `channel_unpublish_queued` — صف حذف پیام هنگام حذف محصول.
- `job_cancelled` — لغو واقعی Job صف با کانال/محصول/اکشن.
- `jobs_marked_unknown` — بازیابی Jobهای گیرکرده و تبدیل به `unknown` با خلاصه شناسه‌ها.
- غنی‌سازی `job_processed` و `job_reconciled` با `product_id`, `variation_id`, `channel`, `status`.
- غنی‌سازی Auditهای `telegram_saved`/`bale_saved`/`telegram_test`/`bale_test`/`telegram_publish_queued`/`bale_publish_queued`.
- **پاک‌سازی:** `sanitizeAuditDetails` کلیدهای حساس (token/password/secret/API key/authorization/cookie) و الگوهای توکن تلگرام/Bearer/`enc:` را Redact می‌کند و طول متن را به 500 کاراکتر محدود می‌کند. Retryهای در انتظار رویداد نهایی تکراری نمی‌سازند.
- **نمای مدیریت:** بخش «رویدادهای اخیر (Audit)» در صفحه گزارش‌ها با آخرین 50 رویداد، کاربر، برچسب ترجمه‌شده، نوع/شناسه شیء و جزئیات پاک‌سازی‌شده.

## ۵. نتایج بررسی‌های محلی

| بررسی | نتیجه |
|---|---|
| `bash bin/lint.sh` | PASS — 27/27 |
| PHPStan سطح ۵ | PASS — ۰ خطا |
| PHPUnit unit | PASS — 49 تست، 4325 assertion |
| Legacy unit | PASS — ۵ فایل، 95 بررسی، ۰ شکست |
| PHPUnit integration | PASS — 31 تست، 403 assertion |
| WP-CLI integration | PASS — 31 مجموعه، 610 بررسی، ۰ شکست |
| Browser Chromium/CDP | PASS — 56/56 (+1 شرطی Skip) |
| رندر انگلیسی/فارسی | PASS — `dir="ltr" lang="en-US"` و `dir="rtl" lang="fa"`، عنوان انگلیسی درست |
| POT / PO / MO | PASS — 1207 رشته، ترجمه انگلیسی 100% |
| Build ZIP | PASS — `build/omniseller-hub-1.15.0.zip`، 39 فایل Runtime، 463,028 بایت، SHA-256: `27414ec1776cd2f439c9788783f9ae172470e89d1b67a6c51f7961bd15329e4e` |

## ۶. موارد انجام‌نشده/محدودیت‌ها (صادقانه)

- **زبان‌های غیر از فارسی/انگلیسی:** ارائه نشده و **NOT TESTED** است؛ `readme.txt` و تاریخچه‌های قدیمی ترجمه نشده‌اند.
- **بازبینی بصری کامل انگلیسی/LTR:** رندر HTML و جهت/زبان بررسی شد و تست مرورگر فارسی PASS شد، اما اسکرین‌شات/بازبینی بصری صفحه‌به‌صفحه انگلیسی انجام نشد.
- **Audit:** نمای فعلی ۵۰ رویداد اخیر را نشان می‌دهد؛ صفحه‌بندی/جست‌وجو/خروجی CSV برای Audit، سیاست نگهداشت/آرشیو خودکار و ارسال به Log بیرونی اضافه نشد. پاک‌سازی خودکار داده‌های حساس فقط روی ثبت‌های جدید اعمال می‌شود و Logهای قدیمی را تغییر نمی‌دهد. رفتار حجم بسیار بالای Audit **NOT TESTED** است.
- **ماژول‌سازی:** `OSH_Admin_Products` هنوز بزرگ‌ترین ماژول است؛ شکستن بیشتر آن (رسانه/قیمت/موجودی) خارج از محدوده این مأموریت انجام نشد. هیچ API عمومی/هوک حذف نشد.
- **ترجمه پویا/ترکیبی:** بعضی جمله‌های ساخته‌شده از concatenation به صورت قطعه‌قطعه ترجمه شده‌اند؛ ساختار جمله انگلیسی طبیعی است اما بازنویسی کامل همه concatenationها انجام نشد.
- **محیط بیرونی:** تست زنده تلگرام/بله، SMTP، Checkout، هاست واقعی، حداقل نسخه‌های PHP/WP/WC، بازبینی مستقل امنیت/دسترس‌پذیری و Deploy/Release/Production همچنان **NOT TESTED/BLOCKED** است. GitHub Actions این شاخه پس از Push اجرا و نتیجه در PR گزارش می‌شود.
- **تصمیم محصولی/نسخه:** نسخه افزونه در `1.15.0` نگه داشته شد و اسکیما `1.13.0` بدون تغییر است؛ افزایش نسخه/Release رسمی نیازمند تصمیم جداگانه مالک است.

## ۷. Pull Request و کارهای باقی‌مانده

- **Pull Request:** شاخه `feature/product-completion` با کامیت‌های `feat(i18n)`، `refactor(core)` و `docs(product)` روی GitHub Push شد و PR شماره **#2** به `main` ایجاد شد: https://github.com/mahditak-coder/omniseller-hub/pull/2 — اجرای GitHub Actions با هر سه Job (PHP 8.1، PHP 8.3 و WordPress integration/browser) PASS شد.
- **کارهای باقی‌مانده از ساخت محصول:** تست روی Staging/Production با پشتیبان و افزونه‌های شخص ثالث؛ تست زنده کانال‌ها/SMTP/Checkout؛ ماتریس حداقل نسخه‌ها؛ بازبینی امنیتی و دسترس‌پذیری مستقل؛ بنچمارک 10k و مهاجرت HPOS↔Legacy؛ تأیید انسانی تعریف گزارش فروش؛ تکمیل زبان‌های دیگر (در صورت نیاز)؛ تصمیم مالک برای نسخه/Release بعدی.
