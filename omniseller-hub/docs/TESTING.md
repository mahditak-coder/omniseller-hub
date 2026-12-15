# راهنمای تست OmniSeller Hub

این سند روش اجرای تست‌ها، پیش‌نیازها و محدودیت‌های واقعی را توضیح می‌دهد.

## ۱. خلاصه

| لایه | مسیر | نیاز به WordPress | نیاز به دیتابیس |
|---|---|---|---|
| Lint | همه فایل‌های PHP | ندارد | ندارد |
| تست واحد | `tests/test-*.php` | ندارد | ندارد |
| تست یکپارچه | `tests/integration/test-*.php` | دارد | دارد (فقط نسخه دورانداختنی) |
| تست مرورگر | `tests/browser/cdp-smoke.mjs` | دارد | دارد |

## ۲. پیش‌نیازها

- PHP 8.0 یا بالاتر (CI با 8.1 و 8.3 اجرا می‌شود)
- WP-CLI (`wp`)
- WordPress 6.0+ و WooCommerce 8.0+
- MariaDB یا MySQL برای تست یکپارچه
- Node.js 18+ و Chromium فقط برای تست مرورگر

## ۳. Lint

```bash
find omniseller-hub -name '*.php' -print0 | xargs -0 -n1 php -l
```

## ۴. تست‌های واحد

```bash
php omniseller-hub/tests/test-release.php
php omniseller-hub/tests/test-pricing.php
php omniseller-hub/tests/test-automation.php
php omniseller-hub/tests/test-utils.php
```

این تست‌ها به WordPress نیاز ندارند. هر فایل در پایان می‌نویسد `N checks, M failures` و با کد خروج غیرصفر در صورت شکست خارج می‌شود.

## ۵. تست مرورگر

```bash
ADMIN_USER=admin ADMIN_PASS=your-password \
CHROME_BIN=chromium-browser \
node omniseller-hub/tests/browser/cdp-smoke.mjs http://127.0.0.1:8099
```

- بدون `ADMIN_PASS` اجرا نمی‌شود.
- روی یک سایت وردپرس در حال اجرا با افزونه فعال اجرا شود.
- بررسی‌ها: ورود، ۱۲ صفحه، RTL، سرریز افقی دسکتاپ/موبایل، فونت محلی، نشت CSS، AJAX وضعیت عملیات و خطاهای JavaScript/شبکه.

## ۶. تست‌های یکپارچه

### چرا WordPress واقعی؟

محیط رسمی PHPUnit وردپرس و ووکامرس در این مخزن نصب نشده است (بدون `composer.json` و بدون کتابخانه تست ووکامرس). به‌جای شبیه‌سازی، تست‌ها روی یک **نصب واقعی WordPress + WooCommerce** با WP-CLI اجرا می‌شوند. این یک محیط جایگزین مستند است؛ Mock به‌جای تست واقعی معرفی نمی‌شود.

### آماده‌سازی یک محیط دورانداختنی

هرگز روی فروشگاه واقعی اجرا نکنید. یک نصب/کلون جدا بسازید و مطمئن شوید نام دیتابیس شامل `test`، `qa`، `sandbox` یا `ci` است.

```bash
# مثال: کلون آزمایشی موجود
cp -r omniseller-hub /path/to/wordpress/wp-content/plugins/omniseller-hub
wp plugin activate omniseller-hub --path=/path/to/wordpress
```

### اجرا

```bash
OSH_TEST_WP_PATH=/path/to/wordpress \
OSH_TEST_ALLOW_WRITE=1 \
OSH_TEST_WP="$(command -v wp)" \
bash omniseller-hub/tests/run-integration.sh
```

اجرای یک مجموعه مشخص:

```bash
OSH_TEST_SUITE="orders security" bash omniseller-hub/tests/run-integration.sh
```

### محافظ‌های ایمنی

`tests/integration/bootstrap.php` در این شرایط اجرا نمی‌شود:

- بدون WordPress (باید با `wp eval-file` اجرا شود)
- وقتی افزونه فعال نیست
- وقتی نام دیتابیس `test/qa/sandbox/ci` ندارد
- وقتی `OSH_TEST_ALLOW_WRITE=1` تنظیم نشده باشد

### مجموعه‌ها

| مجموعه | فایل | پوشش |
|---|---|---|
| فعال‌سازی | `test-activation.php` | ۱۶ جدول، InnoDB، نسخه، کانال‌ها، HPOS |
| ارتقا | `test-upgrade.php` | checkpoint، idempotency، جلوگیری از نزول نسخه |
| رزرو | `test-reservations.php` | Hold، تکرارناپذیری، آزادسازی جزئی و کامل |
| تخصیص | `test-allocations.php` | سقف مجموع، سهم صفر، بیش از موجودی، رندر |
| صف | `test-queue.php` | Batch/Job، retry، dead letter، عدم ارسال تکراری |
| سفارش | `test-orders.php` | کاهش یک‌باره، لغو، بازپرداخت جزئی، HPOS، هم‌ترازی |
| امنیت | `test-security.php` | guard همه هندلرها، nonce، نقش‌ها، اعتبارسنجی، رمز، صفحه‌بندی |
| فاز ۱ | `test-phase1.php` | زمان‌بندی کمپین، ویرایش/لغو، بازار و اولویت قیمت |
| فاز ۲ | `test-phase2.php` | سفارش دستی Canonical، منبع سفارش، وضعیت کانال، موجودی و HPOS |
| فاز ۳ | `test-phase3.php` | Operation Center، Correlation/Actor، Unknown و تطبیق دستی |
| فاز ۴ | `test-phase4.php` | Capabilityها، Sync/Edit تلگرام، Dedupe، Idempotency و Unknown |
| فاز ۵ | `test-phase5.php` | کاتالوگ، انتخاب گروهی، Variation، قیمت مستقیم کانال و اولویت کمپین |
| فاز ۶ | `test-phase6.php` | Workspace، Partial SKU، کمپین Variation و عملیات محصول |
| حذف | `test-uninstall.php` | سیاست حفظ داده و کامل بودن فهرست حذف (بدون حذف واقعی) |

ترتیب پیش‌فرض در `run-integration.sh` همین است. `uninstall` عمداً آخر اجرا می‌شود و در حالت پیش‌فرض هیچ جدولی را حذف نمی‌کند.

## ۷. GitHub Actions

فایل `.github/workflows/tests.yml`:

- `unit`: PHP lint + تست‌های واحد روی PHP 8.1 و 8.3
- `integration`: MySQL 8، نصب واقعی WordPress + WooCommerce، فعال‌سازی HPOS، اجرای مجموعه‌های یکپارچه و تست مرورگر Chromium

Secrets در مخزن قرار نمی‌گیرد؛ اتصال دیتابیس CI عمومی و موقتی است.

## ۸. افزودن تست جدید

1. تست PHP یکپارچه را در `tests/integration/test-<name>.php` بسازید و با `require_once __DIR__ . '/bootstrap.php';` شروع کنید.
2. از `osh_check()` و در پایان `osh_summary()` استفاده کنید.
3. در `finally` همه محصولات/سفارش‌ها/ردیف‌های آزمایشی را پاک کنید.
4. نام مجموعه را به `OSH_TEST_SUITE` پیش‌فرض در `run-integration.sh` اضافه کنید.
5. در `TEST_COVERAGE.md` ثبت کنید.

## ۹. رفع اشکال

- `Refusing to write to database`: نام دیتابیس باید test/qa/sandbox/ci باشد.
- `OmniSeller Hub is not active`: افزونه را در همان نصب فعال کنید.
- خطای اتصال دیتابیس: سرویس MariaDB/MySQL را اجرا کنید.
- Chromium پیدا نشد: `CHROME_BIN` را تنظیم کنید.
