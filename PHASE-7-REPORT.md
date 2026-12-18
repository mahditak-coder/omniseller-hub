# گزارش فاز ۷ — سازگاری و پایداری

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.12.0`
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، ارسال واقعی به کانال/ایمیل، تغییر تنظیمات سرور یا دست‌زدن به `dist/` و گزارش‌های تاریخی `docs/PHASE-*-REPORT.md`.
- **کامیت‌های کد/تست/سند:** `20df6da` (طبقه‌بندی خطای تحویل و `Retry-After`)، `86cb1d5` (حفظ UTF-8 در برش خطاها)، `dd6102a` (حذف `meta_query` ناسازگار صفحه سفارش‌ها)، `61201e8` (حذف هشدارهای فایل‌سیستم رسانه)، `e95091e` (هدف PHP 8.0 در PHPStan)، `be96154` (تست‌های سازگاری/HPOS/خطا) و `541e3fc` (مستندات محدودیت‌ها/تست) و کامیت این گزارش.

## ۱. اهداف فاز و وضعیت

| هدف فاز ۷ (AGENTS.md) | اقدام انجام‌شده | نتیجه |
|---|---|---|
| سازگاری با HPOS/WooCommerce | اعلام HPOS از قبل با `FeaturesUtil::declare_compatibility('custom_order_tables', ...)` روی `before_woocommerce_init` بررسی و تست شد. سفارش دستی، منبع سفارش (`_osh_order_source`) و گزارش فروش با APIهای Canonical WooCommerce تست شدند. فیلتر منبع صفحه سفارش‌ها که در WooCommerce 11.3.2/9.2+ با `meta_query` هشدار می‌داد، به اسکن محدود حداکثر ۱۰ صفحه × ۱۰۰ سفارش Canonical و فیلتر با `OSH_Orders::source()` تغییر کرد تا در HPOS و Legacy کار کند. | PASS محلی در هر دو حالت |
| نسخه‌های هدف PHP/WordPress | `phpstan.neon.dist` به `phpVersion: 80000` محدود شد و تست واحد اهداف اعلام‌شده (`Requires PHP: 8.0`، `Requires at least: 6.0`، `WC requires at least: 8.0`) اضافه شد. نحو همه فایل‌های PHP افزونه/تست با Parser حالت PHP 8.0 بررسی شد. اجرای واقعی روی حداقل نسخه‌ها هنوز NOT TESTED است. | PASS (تحلیل/Parser) / اجرای حداقل نسخه‌ها NOT TESTED |
| پاک‌سازی هشدارها/Deprecationها | همه `@filesize`/`@getimagesize`/`@fopen` از اعتبارسنجی رسانه حذف شد و جای آن‌ها `wp_filesize()`/`wp_getimagesize()` با Fallbackهای بدون هشدار قرار گرفت. برش پیام خطاهای ذخیره‌شده در Job/وضعیت کانال/تاریخچه/تطبیق دستی کاراکتری شد تا UTF-8 چندبایتی نشکند. تست‌ها در محیط محلی با `E_ALL` و نمایش هشدار/Deprecation اجرا شدند. | PASS در محیط محلی؛ افزونه‌های شخص ثالث/PHP و WordPress قدیمی‌تر NOT TESTED |
| رفتار حالت‌های خطا (قطعی شبکه، پاسخ خالی، API down) | `classify()` بازنویسی شد: هر `WP_Error`، Timeout، پاسخ خالی/قطع اتصال، HTTP 200 فاقد Envelope معتبر و HTTP 0/408/5xx «نامشخص» و بدون Retry خودکار هستند. Envelope معتبر `ok:false` بر اساس `error_code` (مانند 400 قطعی/بدون Retry، 429 قابل Retry، 500+ نامشخص) تفکیک می‌شود. `Retry-After` عددی از بدنه یا هدر (شامل هدر آرایه‌ای) خوانده می‌شود. متن خطا Redactشده و حداکثر ۲۰۰ کاراکتر با UTF-8 امن است. | PASS با HTTP جعلی؛ API واقعی BLOCKED/NOT TESTED |

## ۲. تغییرات اصلی

### الف) طبقه‌بندی خطا و پایداری تحویل (`omniseller-hub/includes/class-osh-connectors.php`)

- `WP_Error`های انتقال دیگر قابل Retry خودکار نیستند و همیشه `ambiguous=true`/`retryable=false` هستند؛ ممکن است درخواست نوشتنی قبل از قطع پاسخ به کانال رسیده باشد.
- HTTP 200 با JSON نامعتبر، بدنه خالی یا نبود `ok` معتبر «نامشخص» است.
- Envelope معتبر `ok:false`: `error_code=400` قطعی/ناموفق بدون Retry؛ `error_code=429` قابل Retry با `retry_after`؛ `error_code>=500` نامشخص.
- HTTP غیر 200: 429 قابل Retry با `Retry-After` عددی از بدنه/هدر، 5xx/408/0 نامشخص، بقیه ناموفق قطعی.
- `retryAfterSeconds()` هدر آرایه‌ای/غیراسکالر را امن می‌خواند و `responseSnippet()` با `mb_substr`/Regex یونیکد و `wp_check_invalid_utf8` برش امن UTF-8 و Redact توکن انجام می‌دهد.
- `processJob()` و `reconcileJob()` و `OSH_Channel_State`/`OSH_Batches` پیام‌های خطا را با `mb_substr` برش می‌دهند؛ در تست، بدنه دارای Emoji باعث خطای برش وسط کاراکتر و شکست ذخیره در MySQL می‌شد که رفع شد.

### ب) سازگاری HPOS/ووکامرس (`omniseller-hub/omniseller-hub.php`)

- `pageOrders()` برای فیلتر منبع دیگر `meta_query` به `wc_get_orders()` نمی‌دهد. این پارامتر در WooCommerce 9.2+ روی Data Store قدیمی پشتیبانی نمی‌شود و هشدار می‌داد و در نسخه‌های قدیمی‌تر نادیده گرفته می‌شد.
- فیلتر منبع با اسکن حداکثر ۱۰ صفحه × ۱۰۰ سفارش Canonical (`wc_get_orders()` با صفحه‌بندی و وضعیت) و مقایسه `OSH_Orders::source()` انجام می‌شود؛ نتیجه حداکثر ۳۰ سفارش منطبق را نشان می‌دهد. محدودیت سقف ۱۰۰۰ سفارش اخیر در `KNOWN_LIMITATIONS.md` ثبت شد.
- اعلام سازگاری HPOS موجود و مسیرهای CRUD سفارش/متادیتا/گزارش فروش در هر دو حالت HPOS فعال و Legacy جداگانه بررسی شد.

### ج) رسانه (`omniseller-hub/includes/class-osh-media.php`)

- حذف `@filesize`/`@getimagesize`/`@fopen`.
- استفاده از `wp_filesize()`/`wp_getimagesize()` در WordPress 6.0+ و Fallbackهای خصوصی `fileSize()`/`imageSize()`/`looksLikeVideo()` که با `set_error_handler`/`restore_error_handler` در `finally` بدون هشدار کار می‌کنند.

### د) تست‌ها، تحلیل و مستندات

- `tests/phpunit/unit/CompatibilityTargetsTest.php`: بررسی اهداف اعلامی، `phpVersion: 80000` و نبود فراخوانی‌های Silenced.
- `tests/phpunit/integration/CompatibilityReliabilityTest.php`: اعلام سازگاری HPOS، سفارش دستی Canonical با منبع، ذخیره متادیتا در HPOS فقط با CRUD، گزارش فروش Canonical، رندر صفحه سفارش‌ها با فیلتر منبع و بدون هشدار، و حالت‌های خطا: HTTP 200 خالی/نامعتبر، نبود کد پاسخ، Timeout، Empty reply، Connection reset، Connection refused، HTTP 408/503، Envelope `ok:false` با 400/500/429، `Retry-After` بدنه/هدر عددی/آرایه‌ای، Redact توکن و متن امن UTF-8.
- `omniseller-hub/docs/KNOWN_LIMITATIONS.md`، `TESTING.md`، `TEST_COVERAGE.md` و تغییرات فهرست `readme.txt` به‌روزرسانی شدند. اسناد تاریخی دست‌نخورده ماندند.

## ۳. شواهد تست نهایی (اجرای محلی)

| بررسی | نتیجه واقعی |
|---|---|
| `bash bin/lint.sh` (syntax PHP/JS + PHPCS متمرکز) | **PASS** |
| PHPStan سطح ۵ با `phpVersion: 80000` | **PASS — ۰ خطا** (هشدار محیطی بارگذاری turbo extension در Termux) |
| Parser نحو PHP 8.0 روی ۷۶ فایل PHP افزونه/تست | **PASS — ۰ خطا** |
| PHPUnit unit | **PASS — 24 tests, 194 assertions** |
| PHPUnit integration (WooCommerce 11.3.2؛ ذخیره‌سازی Legacy در دیتابیس `osh_phpunit_test`) | **PASS — 25 tests, 354 assertions** |
| تست‌های واحد قدیمی | **PASS — ۵ فایل، ۰ شکست** |
| مجموعه‌های یکپارچه WP-CLI (HPOS فعال؛ ۳۰ مجموعه) | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| بررسی صفحه سفارش‌ها/منبع/گزارش در HPOS فعال و Legacy غیرفعال (روی `runtime/ci-repro` سپس بازگردانی HPOS به `yes`) | **PASS در هر دو حالت — بدون هشدار؛ در HPOS متادیتای Postmeta خالی و منبع از CRUD خوانده شد** |
| `bash bin/build-plugin.sh` | **PASS — ۳۰ فایل Runtime، `build/omniseller-hub-1.12.0.zip` (۳۸۱۶۴۱ بایت)، SHA-256: `a3c53ec5d93a0a7fb860c95f577cb33666bda812e841bda5549579b47469dbc6`** |

## ۴. موارد BLOCKED / NOT TESTED (صادقانه)

- **ارسال واقعی تلگرام/بله، Rate limit واقعی سرویس‌ها، تحویل واقعی SMTP، پرداخت/Checkout واقعی:** BLOCKED/NOT TESTED بدون توکن/سرویس/پذیرنده واقعی؛ تست‌ها فقط HTTP/ایمیل جعلی محلی دارند.
- **اجرای واقعی روی حداقل نسخه‌های PHP 8.0 / WordPress 6.0 / WooCommerce 8.0 و نسخه‌های 9.x ووکامرس، و ماتریس کامل نسخه‌ها:** NOT TESTED؛ فقط PHPStan/Parser هدف PHP 8.0 و اجرای محلی PHP 8.5.13 / WordPress 7.2 / WooCommerce 11.3.2 انجام شد.
- **هشدارها/Deprecationهای افزونه‌های شخص ثالث، نسخه‌های قدیمی PHP/WordPress و Themeها:** NOT TESTED؛ در محیط محلی هشدار/Deprecation فعالی دیده نشد.
- **مهاجرت داده HPOS↔Legacy، داده واقعی نسخه‌های قدیمی، حجم بیش از ۱۰۰۰ سفارش اخیر در فیلتر منبع صفحه سفارش‌ها و بنچمارک آن:** NOT TESTED؛ سقف فعلی در مستندات ثبت شده است.
- **مجوز واقعی فایل‌ها، TLS/WAF، پیکربندی وب‌سرور/دیتابیس، Uninstall روی Production، Cron/Action Scheduler روی هاست واقعی، تست نفوذ مستقل و ابزارهای امنیتی شخص ثالث:** NOT TESTED/BLOCKED (خارج از دامنه کد افزونه).
- **مرورگر غیر Chromium، دسترس‌پذیری کامل، تست مرورگر تازه (هارنس محلی CDP با `ERR_CONNECTION_REFUSED`) و اجرای واقعی GitHub Actions پس از push:** NOT TESTED/BLOCKED؛ هیچ push، deploy یا tag انجام نشد.

## ۵. کامیت‌های فاز ۷

- `20df6da` — `fix(connectors): classify ambiguous deliveries and parse retry-after`
- `86cb1d5` — `fix(errors): preserve UTF-8 when truncating stored errors`
- `dd6102a` — `fix(orders): avoid unsupported source meta_query on WC 9.2+`
- `61201e8` — `fix(media): avoid silenced filesystem warnings`
- `e95091e` — `build(phpstan): target PHP 8.0 compatibility`
- `be96154` — `test(phase7): cover compatibility targets, HPOS orders and error states`
- `541e3fc` — `docs: document Phase 7 compatibility and reliability`
- کامیت بعدی: `docs: add phase 7 report`

## ۶. معیارهای پذیرش فاز ۷

- [x] سازگاری HPOS/WooCommerce بررسی و مسیر ناسازگار `meta_query` صفحه سفارش‌ها رفع شد؛ هر دو حالت HPOS/Legacy تست شدند.
- [x] اهداف نسخه PHP/WordPress/WooCommerce در تحلیل ایستا/تست ثبت شد و نحو PHP 8.0 همه فایل‌ها بررسی شد.
- [x] هشدارهای Silenced فایل‌سیستم رسانه حذف شد و تست‌ها بدون هشدار/Deprecation محلی PASS شدند.
- [x] حالت‌های خطای قطعی شبکه، پاسخ خالی/نامعتبر، Timeout و API down تعریف و با تست‌های جعلی پوشش داده شدند.
- [x] Redact توکن و UTF-8 امن در متن خطاها و ذخیره‌سازی خطاها حفظ شد.
- [x] تست‌های واحد/یکپارچه جدید اضافه شدند و همه لایه‌های محلی (lint، PHPStan، PHP 8.0 Parser، PHPUnit، legacy unit/integration، build) سبزند.
- [x] مستندات محدودیت‌ها/تست/پوشش و گزارش فاز به‌روزرسانی شدند؛ اسناد تاریخی و `dist/` دست‌نخورده ماندند.
- [x] تغییرات در کامیت‌های کوچک محلی با Conventional Commits ثبت شدند؛ بدون push/deploy/tag.
