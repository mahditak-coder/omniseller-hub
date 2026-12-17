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
node --check omniseller-hub/assets/admin.js
node --check omniseller-hub/tests/browser/cdp-smoke.mjs
```

## ۴. تست‌های واحد

```bash
for f in omniseller-hub/tests/test-*.php; do php "$f" || exit 1; done
```

پنج فایل `test-release.php`، `test-pricing.php`، `test-automation.php`، `test-reports.php` و `test-utils.php` در مجموع ۹۵ بررسی دارند. این تست‌ها به WordPress نیاز ندارند. هر فایل در پایان می‌نویسد `N checks, M failures` و با کد خروج غیرصفر در صورت شکست خارج می‌شود.

## ۵. تست مرورگر

```bash
ADMIN_USER=admin ADMIN_PASS=your-password \
CHROME_BIN=chromium-browser \
node omniseller-hub/tests/browser/cdp-smoke.mjs http://127.0.0.1:8097
```

- بدون `ADMIN_PASS` اجرا نمی‌شود.
- روی یک سایت وردپرس دورانداختنی در حال اجرا با افزونه فعال اجرا شود؛ هرگز روی فروشگاه واقعی اجرا نشود.
- بررسی‌ها: ورود، منوی شش‌بخشی، حذف قیمت بازار/تبدیل ارز، صفحات کلیدی (محصولات، موجودی، همگام‌سازی، سفارش‌ها، گزارش‌ها، قالب‌ها، کمپین سه‌مرحله‌ای، اتوماسیون، کانال‌ها)، بخش عکس و ویدیوی محصول در جزئیات محصول (بارگذاری عکس/ویدیو، لینک مستقیم، دو انتخابگر کتابخانه رسانه، حذف صریح و راهنمای تغییر رسانه پیام منتشرشده)، RTL، سرریز افقی دسکتاپ/موبایل، فونت محلی، نشت CSS، AJAX وضعیت عملیات، خطاهای PHP/JavaScript/شبکه، شفافیت آزمایش اتصال کانال و تاریخچه اعلان ایمیل.
- یک گروه شرطی «ماندگاری انتخاب گروهی» ممکن است در نصب با کاتالوگ کمتر از دو صفحه SKIP شود؛ خروجی گزارش JSON این مورد را ثبت می‌کند.

## ۶. تست‌های یکپارچه

### چرا WordPress واقعی؟

محیط رسمی PHPUnit وردپرس و ووکامرس در این مخزن نصب نشده است (بدون `composer.json` و بدون کتابخانه تست ووکامرس). به‌جای شبیه‌سازی، تست‌ها روی یک **نصب واقعی WordPress + WooCommerce** با WP-CLI اجرا می‌شوند. این یک محیط جایگزین مستند است؛ Mock به‌جای تست واقعی معرفی نمی‌شود.

### آماده‌سازی یک محیط دورانداختنی

هرگز روی فروشگاه واقعی اجرا نکنید. یک نصب/کلون جدا بسازید و مطمئن شوید نام دیتابیس شامل `test`، `qa`، `sandbox` یا `ci` است.

```bash
# مثال: کپی افزونه در نصب آزمایشی
cp -a omniseller-hub /path/to/wordpress/wp-content/plugins/omniseller-hub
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
OSH_TEST_SUITE="phase7a" bash omniseller-hub/tests/run-integration.sh
```

### اجرای حالت HPOS غیرفعال (Legacy/CPT)

روی همان نصب دورانداختنی ابتدا HPOS را غیرفعال کنید (`wp wc hpos disable`) و سپس با پرچم انتظار حالت Legacy اجرا کنید:

```bash
wp wc hpos disable --path=/path/to/wordpress
OSH_EXPECT_LEGACY_ORDERS=1 \
OSH_TEST_WP_PATH=/path/to/wordpress \
OSH_TEST_ALLOW_WRITE=1 \
OSH_TEST_WP="$(command -v wp)" \
bash omniseller-hub/tests/run-integration.sh
```

پس از اجرا HPOS را دوباره فعال کنید (`wp wc hpos enable`).

### محافظ‌های ایمنی

`tests/integration/bootstrap.php` در این شرایط اجرا نمی‌شود:

- بدون WordPress (باید با `wp eval-file` اجرا شود)
- وقتی افزونه فعال نیست
- وقتی نام دیتابیس `test/qa/sandbox/ci` ندارد
- وقتی `OSH_TEST_ALLOW_WRITE=1` تنظیم نشده باشد

### مجموعه‌ها

| مجموعه | فایل | پوشش |
|---|---|---|
| فعال‌سازی | `test-activation.php` | ۱۹ جدول، InnoDB، نسخه، کانال‌ها، HPOS |
| ارتقا | `test-upgrade.php` | checkpoint، Idempotency، جلوگیری از نزول نسخه، Upgrade از checkpoint ۱.۶.۰ |
| رزرو | `test-reservations.php` | Hold، تکرارناپذیری، آزادسازی جزئی و کامل |
| تخصیص | `test-allocations.php` | سقف مجموع، سهم صفر، بیش از موجودی، رندر |
| صف | `test-queue.php` | Batch/Job، Retry، Dead Letter، عدم ارسال تکراری |
| سفارش | `test-orders.php` | کاهش یک‌باره، لغو، بازپرداخت جزئی، HPOS فعال، هم‌ترازی |
| امنیت | `test-security.php` | Guard همه هندلرها، Nonce، نقش‌ها، اعتبارسنجی، رمز، صفحه‌بندی |
| فاز ۱ | `test-phase1.php` | زمان‌بندی کمپین، ویرایش/لغو، بازار و اولویت قیمت |
| فاز ۲ | `test-phase2.php` | سفارش دستی Canonical، منبع سفارش، وضعیت کانال، موجودی و HPOS |
| فاز ۳ | `test-phase3.php` | Operation Center، Correlation/Actor، Unknown و تطبیق دستی |
| فاز ۴ | `test-phase4.php` | Capabilityها، Sync/Edit تلگرام، Dedupe، Idempotency و Unknown |
| فاز ۵ | `test-phase5.php` | کاتالوگ، انتخاب گروهی، Variation، قیمت مستقیم کانال و اولویت کمپین |
| فاز ۶ | `test-phase6.php` | Workspace، Partial SKU، کمپین Variation و عملیات محصول |
| فاز ۷A | `test-phase7a.php` | خطای مبهم HTTP، آزمون دسترسی تلگرام با HTTP جعلی، مالکیت صریح قیمت و Backfill، پایان کمپین، اعلان واقعی ایمیل و UI آن |
| فاز ۷B | `test-phase7b.php` | گزارش فروش Canonical، چرخه کمپین، خلاصه اعلان‌ها و صداقت UI |
| اصلاح RC | `test-remediation*.php` | قفل/ژورنال کمپین، مالکیت، Soft-block اتوماسیون، Cooldown، jdate، Telegram Redaction، صفحه‌بندی Queryها |
| بله | `test-bale.php` | ثبت کانال، رمزنگاری توکن، اثبات اتصال، انتشار/ویرایش روی Host بله، قیمت مستقل، پاک‌سازی پیکربندی کانال منسوخ و رندر صفحه |
| قالب‌ها | `test-templates.php` | چهار قالب پیشنهادی، پیش‌فرض مستقل هر کانال، رندر داده واقعی، حذف خط خالی، متغیر ناشناخته، محدودیت کپشن/متن، انتخاب قالب و متن یک محصول و بازگردانی |
| رسانه محصول | `test-media.php` | عکس SVG → پیام متنی بدون `sendPhoto`، عکس واقعی PNG → `sendPhoto` + ویرایش کپشن، ویدیو/لینک مستقیم → `sendVideo` + ویرایش کپشن، رد لینک صفحه و فایل جعلی، تشخیص تغییر رسانه و جلوگیری از ویرایش کپشن، خطای HTTP 200 با `ok:false`، بازگشت متن فقط در رد قطعی ۴۰۰، هندلر با Nonce/دسترسی/اعتبارسنجی/Audit و تغییر Fingerprint |
| ردیابی منبع | `test-tracking.php` | لینک دقیق محصول با UTM، پذیرش فقط تلگرام/بله، Session/Cookie، انتساب سفارش HPOS/Legacy، عدم بازنویسی منبع و گزارش تفکیک‌شده |
| تکمیل | `test-completion.php` | اعتبارسنجی دسته/ارز/کمپین، CSV، تنظیمات Uninstall، هندلرهای واقعی قواعد و قیمت |
| حذف | `test-uninstall.php` | سیاست حفظ داده و کامل بودن فهرست حذف (بدون حذف واقعی در مجموعه خودکار) |

ترتیب پیش‌فرض در `run-integration.sh` همه ۲۶ مجموعه را اجرا می‌کند (`activation upgrade phase1 phase2 phase3 phase4 phase5 phase6 phase7a phase7b remediation remediation-automation remediation-ownership remediation-misc remediation-queries bale templates media tracking completion reservations allocations queue orders security uninstall`). `uninstall` عمداً آخر اجرا می‌شود و در حالت پیش‌فرض هیچ جدولی را حذف نمی‌کند.

### نکته درباره ایمیل و HTTP در تست‌ها

- تست‌های `test-phase7a.php` مسیر `wp_mail` را با فیلتر `pre_wp_mail` و تلگرام را با `pre_http_request` Mock می‌کنند؛ `test-bale.php` همین کار را برای `https://tapi.bale.ai` انجام می‌دهد. هیچ پیام/ایمیل واقعی ارسال نمی‌شود و این Mock جایگزین تست زنده نیست.
- در محیط Termux ممکن است خطای `sh: /usr/sbin/sendmail: inaccessible or not found` در مجموعه‌های قدیمی سفارش دیده شود؛ این خطای محیطی ازقبل‌موجود است.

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
- خروجی تست مرورگر: اسکریپت `cdp-smoke.mjs` گزارش JSON را به stdout می‌نویسد و در صورت شکست با کد غیرصفر خارج می‌شود.
