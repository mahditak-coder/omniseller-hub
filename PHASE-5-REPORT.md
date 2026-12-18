# گزارش فاز ۵ — آزمون‌پذیری، تست‌های P0، تحلیل ایستا، CI و بسته Runtime

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.12.0`
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، ارسال واقعی به کانال/ایمیل، تغییر تنظیمات سرور یا حذف/بازنویسی آرشیوهای قدیمی.
- **کامیت‌های فاز:** `2b0ad94` (رفع خطاهای تحلیل ایستا)، `4068db9` (ابزار توسعه، PHPStan و بوت‌استرپ‌های PHPUnit)، `3fd3117` (تست‌های واحد PHPUnit)، `2bd1e40` (تست‌های یکپارچه P0 و اصلاح بوت‌استرپ)، `b798dd1` (اسکریپت‌های lint/legacy/build و PHPCS)، `f77aa98` (CI کامل) و `b91786d` (مستندات) + کامیت این گزارش.

## ۱. اهداف فاز و وضعیت

| هدف فاز ۵ (AGENTS.md) | اقدام انجام‌شده | نتیجه |
|---|---|---|
| استانداردسازی ساختار تست به unit + integration (PHPUnit + WP test suite) | وابستگی‌های توسعه Composer اضافه شد: PHPUnit 10.5، `wp-phpunit/wp-phpunit`، polyfillها، PHPStan و PHPCS. کانفیگ‌های `phpunit.xml.dist` و `phpunit-integration.xml.dist` و بوت‌استرپ‌های جدا ساخته شد. مجموعه‌های قدیمی بدون وابستگی و WP-CLI حفظ شدند. | انجام‌شده |
| تست مسیرهای P0 و اجرا در CI | ۵ فایل تست واحد PHPUnit (۲۰ تست / ۱۷۴ assertion) و ۶ کلاس تست یکپارچه P0 (۱۸ تست / ۲۱۷ assertion) با fixtureهای مستقل و پاک‌سازی در `finally` اضافه شد. | PASS محلی |
| پوشش الزامی مسیرهای حساس (پرداخت، دسترسی، صف، حذف/ویرایش داده) | امنیت/دسترسی و nonce؛ سفارش/موجودی/رزرو؛ صف/تسک/retry/dead-letter/هم‌زمانی؛ حذف پیام منتشرشده و رد ویرایش نامعتبر؛ قیمت/اعتبارسنجی؛ اتوماسیون/اعلان با وضعیت صادقانه. | PASS محلی با داده واقعی WooCommerce؛ سرویس‌های خارجی Mock و موارد زنده BLOCKED/NOT TESTED |
| CI شامل lint + static analysis + tests + build روی هر PR | `.github/workflows/tests.yml` بازنویسی شد: job کیفیت روی PHP 8.1/8.3 و job یکپارچه روی PHP 8.3 با MySQL 8 شامل PHPUnit integration، ۳۰ مجموعه WP-CLI و مرورگر. | پیکربندی‌شده؛ اجرای واقعی GitHub Actions بدون push قابل تأیید نیست |
| ساخت بسته آماده و قابل بازتولید | `bin/build-plugin.sh` بسته Runtime قطعی با checksum می‌سازد و سلامت/نبود فایل توسعه/هم‌راستایی نسخه را بررسی می‌کند. | PASS |

## ۲. تغییرات اصلی

### الف) ابزار توسعه و تحلیل ایستا صرفاً Development

- `composer.json` و `composer.lock` اضافه شدند (وابستگی‌ها در `vendor/` و در گیت نیستند؛ در بسته Runtime هم نیستند).
- PHPStan سطح ۵ با `szepeviktor/phpstan-wordpress` و stubهای WooCommerce روی کل کد افزونه اجرا شد. ۳۲ خطای تایپی/نوعی در ۷ فایل منبع اصلاح شد و نتیجه فعلی **۰ خطا** است. هیچ baseline یا `@phpstan-ignore` برای پنهان‌کردن خطا اضافه نشد.
- PHPCS با فایل `phpcs.xml.dist` و مجموعه متمرکز قواعد امنیتی/کیفیتی WPCS فعال شد. دو sniff مربوط به `base64` برای پاکت اعتبارنامه رمزنگاری‌شده به‌صورت مستند کنار گذاشته شد. **استاندارد کامل WordPress روی کد قدیمی تمیز نیست** و ادعای انطباق کامل WPCS وجود ندارد.

### ب) تست‌های واحد PHPUnit (`tests/phpunit/unit/`)

- `PricingTest.php`، `AutomationTest.php`، `ReportsTest.php`، `UtilsTest.php`، `TemplatesAndMediaTest.php`.
- بدون WordPress و دیتابیس؛ شامل اولویت قیمت/قواعد، تصمیم اتوماسیون، نگاشت صادقانه گزارش/اعلان، تاریخ جلالی/منطقه زمانی و قواعد قالب/رسانه.

### ج) تست‌های یکپارچه PHPUnit (`tests/phpunit/integration/`)

- `OshIntegrationTestCase.php`: helper مشترک برای ساخت محصول ساده/Variation واقعی، حذف سفارش/بازپرداخت، گرفتن redirect هندلرها، snapshot/بازیابی کانال و پاک‌سازی fixture.
- `SecurityAccessTest.php`: رد capability/nonce نامعتبر، بررسی static همه هندلرهای `admin_post_osh_*` برای عبور از `guard()`، AJAX با nonce/capability، sanitize ورودی و رد رمز plaintext قدیمی.
- `MessageDeletionTest.php`: حذف پیام منتشرشده تلگرام و Idempotency، محصول هرگز منتشرنشده بدون job/HTTP، endpoint بله، خطای حذف و retry فقط با مدیر مجاز و nonce معتبر.
- `QueueProcessingTest.php`: خطای 429 سپس موفقیت بدون ارسال تکراری، اقدام ناشناخته، batch با retry/dead-letter/عدم تاریخچه تکراری، تسک پایدار با cursor، بازیابی lease کهنه و عدم replay.
- `InventoryOrdersTest.php`: رزرو idempotent و آزادسازی جزئی/کامل؛ کاهش یک‌باره موجودی سفارش پرداخت‌شده، بازگردانی با لغو، آزادسازی hold با بازپرداخت جزئی و reconcile hold اصلی.
- `PricingValidationTest.php`: رد مبلغ/دسته نامعتبر، الزام پیش‌نمایش منطبق و اعمال batch با به‌روزرسانی قیمت/تاریخچه.
- `AutomationNotificationsTest.php`: Soft-block با حفظ قیمت/مالکیت و توقف انتشار، آزادسازی با بازیابی موجودی، عدم تکرار، dedupe/cooldown، شمارش جداگانه خطا، retry/backoff تا terminal failed و ثبت صادقانه `accepted` با `transport_accepted=true` و `delivery_confirmed=false`.
- بوت‌استرپ یکپارچه در محیط تست وردپرس مجوز `manage_woocommerce` را برای نقش administrator تست فراهم می‌کند (معادل فعال‌سازی WooCommerce) و فایل `wp-tests-config` موقت با محافظ نام دیتابیس (`test/qa/sandbox/ci`) می‌سازد.

### د) اسکریپت‌ها و بسته Runtime (`bin/`)

- `bin/lint.sh`: `php -l` همه فایل‌های PHP افزونه/تست، `node --check` فایل‌های JS/MJS و اجرای PHPCS با `phpcs.xml.dist`.
- `bin/run-legacy-unit-tests.sh`: اجرای هر ۵ فایل قدیمی و جمع‌زدن شکست‌ها.
- `bin/build-plugin.sh`: بررسی نسخه با `test-release.php`، ساخت ZIP قطعی `build/omniseller-hub-<version>.zip` فقط از فایل‌های Runtime (`omniseller-hub.php`، `uninstall.php`، `readme.txt`، `includes/`، `assets/`)، رد کردن فایل تست/مستندات/vendor/build/dist، بررسی سلامت آرشیو و ترتیب، و تولید checksum SHA-256. آرشیوهای تاریخی `dist/omniseller-hub-1.10.0.zip` و `1.11.0.zip` دست‌نخورده ماندند.

### ه) CI

- Job `unit` روی PHP 8.1 و 8.3: نصب Composer، lint (PHP/JS/WPCS)، PHPStan سطح ۵، PHPUnit unit، legacy unit، build و آپلود ZIP/checksum به‌عنوان artifact.
- Job `integration` روی PHP 8.3 و MySQL 8: آماده‌سازی WordPress + WooCommerce + HPOS، اجرای PHPUnit integration روی کتابخانه تست وردپرس، ۳۰ مجموعه WP-CLI و تست مرورگر Chromium/CDP.
- همه مراحل روی `push` و Pull Request به `main` اجرا می‌شوند؛ Secrets در مخزن قرار نگرفته است.

### و) مستندات

- `omniseller-hub/docs/TESTING.md` با دستورها و ساختار جدید لایه‌ها بازنویسی شد.
- `omniseller-hub/docs/TEST_COVERAGE.md` ماتریس پوشش P0 و نتایج واقعی فاز ۵ را اضافه کرد.
- `omniseller-hub/docs/KNOWN_LIMITATIONS.md` برای نسخه 1.12.0 و محدودیت‌های صادقانه ابزارهای جدید به‌روزرسانی شد.
- فایل‌های تاریخی `docs/PHASE-*-REPORT.md` و گزارش‌های قبلی ریشه دست‌نخورده ماندند.

## ۳. شواهد تست نهایی

| بررسی | نتیجه واقعی محلی |
|---|---|
| Lint PHP همه فایل‌ها + JS + PHPCS متمرکز | **PASS** |
| تحلیل ایستا PHPStan سطح ۵ | **PASS — ۰ خطا** (هشدار بارگذاری turbo extension فقط مربوط به محیط Termux) |
| PHPUnit unit | **PASS — 20 tests, 174 assertions** |
| تست‌های واحد قدیمی | **PASS — 5 فایل، 95 بررسی، ۰ شکست** |
| PHPUnit integration با `WP_UnitTestCase` | **PASS — 18 tests, 217 assertions** (PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، دیتابیس دورانداختنی `osh_phpunit_test`) |
| مجموعه‌های یکپارچه WP-CLI | **PASS — 30 مجموعه، 595 بررسی، ۰ شکست** (فقط هشدار محیطی `sendmail` در محیط Termux) |
| ساخت بسته Runtime | **PASS — 30 فایل Runtime، ZIP قطعی `1.12.0`، checksum هم‌خوان** |
| اجرای تازه Browser/CDP | **NOT TESTED** — هارنس محلی headless/CDP با `ERR_CONNECTION_REFUSED`؛ پیکربندی CI حفظ شده، فقط سابقه تاریخی موجود است |
| اجرای واقعی GitHub Actions | **NOT TESTED بدون push** — پیکربندی YAML و دستورهای محلی آن PASS است |

توضیح صادقانه: در محیط Termux محلی باینری `composer` نصب نبود؛ معادل دقیق اسکریپت‌های Composer به‌صورت مستقیم اجرا شد (`bash bin/lint.sh`، `vendor/bin/phpstan`، `vendor/bin/phpunit`، `bash bin/run-legacy-unit-tests.sh`، `bash bin/build-plugin.sh`). در CI، همین اسکریپت‌ها از طریق `composer` با PHP 8.1/8.3 اجرا می‌شوند.

## ۴. موارد BLOCKED / NOT TESTED (صادقانه)

- **ارسال زنده تلگرام/بله با توکن واقعی، تحویل واقعی ایمیل/SMTP، پرداخت/Checkout واقعی، کرون/Action Scheduler روی هاست واقعی و Uninstall روی داده Production:** BLOCKED/NOT TESTED؛ تست‌ها فقط Mock محلی و HTTP جعلی دارند.
- **پوشش کامل مجموعه تست رسمی WooCommerce:** استفاده نشده؛ تست‌ها روی هسته واقعی WordPress + WooCommerce واقعی با `WP_UnitTestCase` هستند، نه `WC_Unit_Test_Case`.
- **حداقل نسخه‌های اعلامی PHP 8.0، WordPress 6.0، WooCommerce 8.0:** NOT TESTED؛ PHPUnit 10.5 حداقل PHP 8.1 دارد و CI فقط PHP 8.1/8.3 را اجرا می‌کند.
- **استاندارد کامل WordPress/WPCS:** تمیز نیست و ادعا نمی‌شود؛ فقط مجموعه متمرکز `phpcs.xml.dist` PASS است.
- **مهاجرت HPOS↔Legacy، مرورگرهای غیر Chromium، دسترسی‌پذیری کامل، بازبینی امنیتی مستقل، Rate limit واقعی سرویس‌ها و اجرای CI پس از push:** NOT TESTED.
- **تست مرورگر تازه:** به دلیل خطای محیط محلی CDP/headless اجرا نشد؛ نتیجه تاریخی CI 54/54 جایگزین اجرای تازه نیست.

## ۵. کامیت‌های فاز ۵

- `2b0ad94` — `fix(types): resolve level-5 static analysis type errors`
- `4068db9` — `chore(tooling): add Composer dev toolchain, PHPStan and PHPUnit bootstraps`
- `3fd3117` — `test(unit): add PHPUnit unit suites for pricing, automation, reports, utils and templates`
- `2bd1e40` — `test(integration): add PHPUnit integration coverage for P0 paths`
- `b798dd1` — `chore(quality): add lint, legacy-test and deterministic build scripts`
- `f77aa98` — `ci: run lint, static analysis, PHPUnit integration and build on PRs`
- `b91786d` — `docs: document Phase 5 test layers and honest limitations`
- کامیت بعدی: `docs: add phase 5 report`

## ۶. معیارهای پذیرش فاز ۵

- [x] ساختار تست استاندارد unit + integration با PHPUnit و کتابخانه تست WordPress اضافه شد و تست‌های قبلی حفظ شدند.
- [x] مسیرهای P0 شامل امنیت/دسترسی، سفارش/موجودی، صف/تسک، حذف/ویرایش داده، قیمت و اتوماسیون/اعلان تست دارند.
- [x] تحلیل ایستا PHPStan سطح ۵، lint PHP/JS و PHPCS متمرکز PASS است.
- [x] CI روی push/PR شامل lint + static analysis + unit/legacy + PHPUnit integration + WP-CLI integration + build است.
- [x] ساخت بسته Runtime قطعی با checksum و بدون فایل توسعه انجام می‌شود و `dist/` قدیمی دست‌نخورده است.
- [x] گزارش‌ها/مستندات به‌روزرسانی و موارد BLOCKED/NOT TESTED صادقانه ثبت شدند.
- [x] همه تغییرات در کامیت‌های کوچک محلی با Conventional Commits ثبت شدند؛ هیچ push یا deploy انجام نشد.
