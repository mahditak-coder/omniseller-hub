# پوشش تست OmniSeller Hub

## نهایی‌سازی 1.16.4 — نسخه بازیابی‌شده از پشتیبان (۲۲ دسامبر ۲۰۲۶)

پیکربندی Jungle WP به `127.0.0.1:3307` و `http://127.0.0.1:8098` اشاره می‌کند. سرویس فعال MariaDB متعلق به datadir موقت ایزوله بود و `osh_qa_1319` نداشت؛ datadir قدیمی `runtime/mysql` شامل چند schema است، پس سرویس آن بدون اثبات جداسازی راه‌اندازی نشد. dump پیش از 1.16.2 سالم بود (gzip OK، ۷۳ جدول) و بدون overwrite در MariaDB کاملاً جدا با نام `osh_qa_1319_recovered_final_20261222` بازیابی شد. این محیط **نسخه بازیابی‌شده از پشتیبان است، نه همان Jungle قبلی**. فایل‌های WP اصلی و Production تغییر نکردند.

| لایه | نتیجه |
|---|---|
| Lint + PHPCS متمرکز | **PASS — 26/26** |
| PHPStan سطح ۵ | **PASS — ۰ خطا** (هشدار startup افزونه native ناسازگار با Termux، غیرمسدودکننده) |
| Orchestrator `composer check` | **NOT RUN** — فرمان `composer` در PATH نیست؛ همه اجزای lint/POT/PHPStan/unit/legacy/build جداگانه اجرا و PASS شدند. |
| PHPUnit unit | **PASS — 51 تست، 25,398 assertion** |
| PHPUnit integration | **PASS — 52 تست، 826 assertion** |
| Legacy unit | **PASS — ۵ فایل، ۹۵ بررسی، ۰ شکست** |
| WP-CLI integration | **PASS — 31 مجموعه، 634 بررسی، ۰ شکست**؛ شامل pricing/preview/apply/undo، campaign scheduling/end/cancel/manual-price, HPOS, 10k scale و queue concurrency (19/19) |
| Regression queue | **PASS**؛ state-write failure، محصول حذف‌شده بین HTTP mock و ذخیره state، خطای آزادسازی dedupe، شناسه و active key، reconcile/recovery، جلوگیری از انتشار تکراری و حفظ وضعیت Job جدیدتر هنگام reconcile Job قدیمی |
| Browser واقعی Chromium/CDP | **PASS — 65/65** روی clone بازیابی‌شده؛ ۰ خطای کنسول/شبکه، ۱۵۰ محصول؛ کانال‌ها غیرفعال و credentialها پاک شدند |
| POT/PO/MO | **PASS — 1,231 رشته POT، 1,232 ورودی MO با header؛ build-pot check و I18nTest** |
| بسته محلی 1.16.4 | **PASS — ۳۸ فایل، 478,987 بایت، SHA-256: `bcdcc8b64e19ba34e0b3ebdf659ae4f01b08646ede93fd3c739db1394555916b`** |
| پشتیبان پیش از نصب روی clone | **PASS — DB gzip قابل‌بازیابی و افزونه 1.16.3؛ فایل‌ها در مسیر موقت مجزا با مجوز محدود نگهداری شدند** |
| بازیابی و نصب clone | **PASS — نسخه 1.16.4 فعال، دیتابیس InnoDB سالم، اسکیمای 1.14.0؛ بسته محلی از طریق WP-CLI نصب شد** |
| سلامت داده clone نهایی | **PASS — شمارش‌های پایه دقیقاً حفظ شد:** 150 محصول، 1 سفارش، 8 کمپین، 6 Job، 2 وضعیت کانال، 136 قیمت کانال، 325 تاریخچه قیمت، 8 batch، 2 task |
| پاک‌سازی fixtureها | **PASS — سه DB موقت تستی حذف شدند؛ DB نهاییِ بازیابی‌شده از پشتیبان حفظ شد. هش قیمت عادی/حراج محصولات در cloneهای تست با baseline یکسان بود.** |
| انتشار زنده Telegram/Bale | **BLOCKED/NOT TESTED**؛ مقصد خصوصی آزمایشی تأییدشده در دسترس نبود. همه درخواست‌های تست queue با HTTP mock اجرا شدند و هیچ پیام واقعی ارسال نشد. |
| ممیزی مستقل | **PASS — HEAD `6002904` بدون ایراد مسدودکننده؛ M1 (overwrite وضعیت جدیدتر در reconcile) و MINORها اصلاح و regression اضافه شد.** |
| CI / GitHub | **CI PR #7 سبز (PHP 8.1/8.3 + WordPress integration/browser). merge/tag/Release تا مجوز صریح مالک انجام نشده است.** |
| Jungle اصلی / GitHub | **Jungle اصلی هنوز DB/service در دسترس ندارد؛ نصب فقط روی clone بازیابی‌شده انجام شد.** |

در اجرای Browser smoke یک batch قیمت ۱۲ردیفی با وضعیت `pending` در DB موقت دیده شد؛ batch اجرا نشد، قیمت‌های WooCommerce/قیمت کانال و تاریخچه نسبت به baseline تغییر نکردند، و DB تستی حذف شد. ممیزی مستقل و CI برای commit `6002904` PASS شد؛ نسخهٔ با اصلاحات ممیزی پس از commit/CI دوباره بررسی و برای merge/Tag/Release به مجوز صریح مالک نیاز دارد.

## رفع ایراد مسدودکننده ممیزی مستقل — نسخه 1.16.3 (۲۱ دسامبر ۲۰۲۶)

| لایه | نتیجه |
|---|---|
| Lint + PHPCS متمرکز | **PASS — 26/26** |
| تحلیل ایستا PHPStan سطح ۵ | **PASS — ۰ خطا** |
| PHPUnit unit | **PASS — 51 تست، 25297 assertion** |
| Legacy unit | **PASS — ۵ فایل، ۱۵ بررسی، ۰ شکست** |
| PHPUnit integration | **PASS — 48 تست، 769 assertion** |
| WP-CLI integration (HPOS فعال) | **PASS — 31 مجموعه، 626 بررسی، ۰ شکست (phase7a: 70 بررسی شامل ۵ تست رگرسیون گیت انتشار)** |
| E2E واقعی HTTP گیت انتشار روی QA | **PASS — مسدودسازی queued/unknown/failed با remote_id باقی‌مانده و unknown بدون remote_id؛ صفر Job/ارسال جدید؛ فیکسچر پاک شد** |
| Browser Chromium/CDP روی QA | **PASS — 65/65** |
| POT/PO/MO | **PASS — 1226 رشته POT، 1227 ورودی MO؛ `build-pot.php --check` و I18nTest** |
| بسته Runtime | **PASS — `build/omniseller-hub-1.16.3.zip`، ۳۸ فایل، 475,148 بایت، SHA-256: `e2f2897add555722f67ec4df8b144c1fff9dd78d04c747c0513d2a155f432431`** |
| نصب روی Jungle QA | **PASS — نسخه 1.16.3؛ اسکیمای 1.14.0؛ ۳۸ فایل هم‌هش با ZIP؛ داده پایه حفظ شد** |
| ممیزی مستقل نهایی | **نسخه 1.16.2 توسط ممیز مستقل نهایی REJECT شد (یک ایراد مسدودکننده)؛ ایراد در 1.16.3 رفع و تست شد؛ تأیید مجدد مستقل به‌دلیل محدودیت سهم ارائه‌دهنده BLOCKED/NOT TESTED است** |

## QA جامع E2E و نسخه 1.16.2 — ۲۱ دسامبر ۲۰۲۶ (Jungle QA: `osh-1319`)

| لایه | نتیجه |
|---|---|
| Lint + PHPCS متمرکز | **PASS — 26/26** |
| تحلیل ایستا PHPStan سطح ۵ (هدف PHP 8.0) | **PASS — ۰ خطا** |
| PHPUnit unit | **PASS — 51 تست، 25277 assertion** |
| Legacy unit | **PASS — ۵ فایل، ۰ شکست** |
| PHPUnit integration | **PASS — 48 تست، 769 assertion** |
| WP-CLI integration (HPOS فعال) | **PASS — 31 مجموعه، 621 بررسی، ۰ شکست** |
| E2E قیمت‌گذاری گروهی (HTTP واقعی + Action Scheduler + Woo/DB) | **PASS — 43/43 بررسی اصلی + 13/13 بررسی Retry/خطای جزئی/سقف تلاش** |
| E2E کمپین/Jalali/بازگردانی/تعارض (HTTP واقعی + زمان‌بند + Woo/DB) | **PASS — 98/98** |
| E2E صفحه‌های مدیریت + پیش‌نمایش ۱۵۶ محصول + گیت‌های انتشار Telegram | **PASS — 28/28؛ ۱۳ صفحه HTTP 200 بدون خطای PHP؛ ۰ ارسال Telegram** |
| Browser Chromium/CDP روی Jungle QA | **PASS — 65/65، ۰ خطای کنسول/شبکه** |
| POT/PO/MO | **PASS — 1225 رشته POT، 1226 ورودی MO؛ `build-pot.php --check` و I18nTest** |
| ساخت بسته Runtime | **PASS — `build/omniseller-hub-1.16.2.zip`، ۳۸ فایل، 474,090 بایت، SHA-256: `a0b3179e2ce737611e8b1073d4583c70de124bd78ae36d1cec30b81271e93669`** |
| نصب روی Jungle QA (`osh-1319`) | **PASS — نسخه 1.16.2 فعال؛ اسکیمای 1.14.0؛ ۳۸ فایل نصب‌شده هم‌هش با ZIP؛ داده پایه حفظ و داده آزمایشی پاک شد (۱۵۰ محصول، ۵۰ تنوع، ۸ کمپین، ۳۲۵ تاریخچه، ۱۷۹ Audit)** |
| Telegram زنده | **BLOCKED — مقصد کانال عمومی بدون نشانه تست؛ هیچ پیام جدیدی ارسال نشد؛ ارسال/Retry/Timeout/Dedupe زنده NOT TESTED** |
| Bale زنده | **NOT TESTED — کانال غیرفعال و بدون اعتبارنامه واقعی** |
| ممیزی مستقل | **BLOCKED — چهار ممیز تخصصی و ممیز نهایی به‌دلیل محدودیت سهم ارائه‌دهنده متوقف شدند؛ فقط ممیز Telegram (read-only) نتیجه داد** |
| محدودیت‌های بیرونی | Production مالک، SMTP/پرداخت/بازپرداخت واقعی، حداقل نسخه‌های اعلامی، مرورگرهای غیر Chromium/صفحه‌خوان واقعی، افزونه‌های شخص ثالث و تست نفوذ مستقل **NOT TESTED** |

## قیمت‌گذاری گروهی، کمپین‌ها و Jalali — ۲۱ دسامبر ۲۰۲۶ (نسخه 1.16.1)

| لایه | نتیجه |
|---|---|
| Lint + PHPCS متمرکز | **PASS — 26/26** |
| تحلیل ایستا PHPStan سطح ۵ (هدف PHP 8.0) | **PASS — ۰ خطا** |
| PHPUnit unit | **PASS — 51 تست، 25197 assertion** |
| Legacy unit | **PASS — ۵ فایل، ۰ شکست** |
| PHPUnit integration | **PASS — 48 تست، 769 assertion** |
| WP-CLI integration (HPOS فعال) | **PASS — 31 مجموعه، 615 بررسی، ۰ شکست** |
| Browser Chromium/CDP روی Jungle QA | **PASS — 65/65، ۰ خطای کنسول/شبکه** |
| Smoke زنده قیمت واقعی WooCommerce/کانال روی QA | **PASS — ۱۸ بررسی موفق، ۰ شکست؛ داده آزمایشی پاک شد** |
| POT/PO/MO | **PASS — 1221 رشته؛ `build-pot.php --check` و I18nTest** |
| نصب واقعی روی Jungle QA (`osh-1319`) | **PASS — پشتیبان DB/افزونه 1.16.0؛ نسخه 1.16.1؛ اسکیمای 1.14.0؛ ستون `category_ids`؛ مهاجرت وضعیت‌ها؛ ۳۸ فایل هم‌هش با ZIP (`473,772` بایت، SHA-256: `f2319b830a1311520fec84f97a29be10d1c21fb15a4b929fa68c0f8e3ebbba6a`)؛ داده تاریخی حفظ شد** |
| محدودیت‌های بیرونی | ارسال زنده تلگرام/بله، SMTP واقعی، Checkout/پرداخت واقعی، حداقل نسخه‌های اعلامی، مرورگرهای غیر Chromium و Production مالک **NOT TESTED/BLOCKED**؛ ممیزی مستقل خودکار به‌دلیل محدودیت سهم ارائه‌دهنده کامل نشد و باید صریح ثبت شود |



## بازنشستگی چند انبار و تخصیص سهم موجودی — ۲۰ دسامبر ۲۰۲۶ (نسخه 1.16.0)

این نسخه چند انبار و تخصیص سهم موجودی کانال را به‌طور کامل از Runtime بازنشسته کرد (حذف `class-osh-allocations.php` و `test-allocations.php`، حذف فرم/جدول/هندلرهای تخصیص و فیلتر/ورودی/خلاصه انبار، حذف دروازه‌های تخصیص از آمادگی انتشار و مرکز همگام‌سازی، حذف `adjustStock()`). WooCommerce تنها مرجع موجودی است؛ رزرو جدید فقط در `main` ساخته می‌شود، `adjustInventory()` درخواست انبار غیرمرکزی را رد می‌کند و اسکیمای دیتابیس روی `1.13.0` ثابت است. جدول `channel_allocations`، ستون‌های `warehouse`، ردیف‌های تاریخی و برچسب‌های Audit قدیمی حفظ می‌شوند اما در تصمیم‌های فعال اثری ندارند. تست جدید `test-inventory-retirement.php` جایگزین `test-allocations.php` شد و تست‌های رزرو/سفارش/فاز ۲، `InventoryOrdersTest.php`، `cdp-smoke.mjs` و POT/PO/MO هم‌راستا شدند.

| لایه | نتیجه |
|---|---|
| Lint + PHPCS متمرکز | **PASS — 26/26** |
| تحلیل ایستا PHPStan سطح ۵ (هدف PHP 8.0) | **PASS — ۰ خطا** |
| بررسی نحو PHP 8.0 با `php-parse` | **PASS — ۹۳ فایل، ۰ خطا** |
| PHPUnit unit | **PASS — 49 تست، 24228 assertion** |
| Legacy unit | **PASS — ۵ فایل، ۹۵ بررسی، ۰ شکست** |
| PHPUnit integration | **PASS — 31 تست، 401 assertion** |
| WP-CLI integration (HPOS فعال) | **PASS — 31 مجموعه، 615 بررسی، ۰ شکست** |
| Browser Chromium/CDP | **PASS — ci-repro: 56/56 (+1 شرطی Skip)؛ Jungle QA: 59/59، ۰ خطای کنسول/شبکه** |
| POT/PO/MO | **PASS — 1175 رشته؛ 1175/1175 ترجمه انگلیسی؛ MO معتبر GNU (پارس با WordPress `MO` و Python `GNUTranslations`)؛ `build-pot.php --check` PASS** |
| ساخت بسته Runtime | **PASS — `build/omniseller-hub-1.16.0.zip`، ۳۸ فایل، 456,734 بایت، SHA-256: `58f2acb19c1b4a99bc045551d2c67df485dcc600b1acd79dbfb65083ac9347e5`؛ `sha256sum -c` PASS؛ بسته‌های قبلی 1.10–1.15 بایت‌به‌بایت بدون تغییر** |
| نصب واقعی روی Jungle QA (`osh-1319`) | **PASS — پشتیبان DB + پوشه افزونه 1.15.0 گرفته شد؛ نصب/فعال‌سازی 1.16.0؛ ۳۸ فایل بسته با هش یکسان؛ ۲۱ جدول و اسکیمای `1.13.0` سالم؛ ۹ صفحه مدیریت HTTP 200 بدون خطای PHP؛ بدون کنترل/برچسب انبار یا تخصیص** |
| محدودیت‌های بیرونی | ارسال زنده تلگرام/بله، SMTP واقعی، Checkout/پرداخت واقعی، حداقل نسخه‌های اعلامی و مرورگرهای غیر Chromium **NOT TESTED/BLOCKED**؛ انتشار GitHub Release پس از تأیید مستقل انجام می‌شود |

## تکمیل محصول — گزارش تاریخی ۱۹ دسامبر ۲۰۲۶ (شاخه `feature/product-completion`، نسخه 1.15.0)

> این بخش و بخش‌های پایین‌تر گزارش تاریخی نسخه‌های قبلی‌اند؛ اعداد مربوط به همان زمان است و وضعیت جاری 1.16.0 در جدول بالا آمده است.

این مرحله سه محور را تکمیل کرد: (۱) پوشش کامل i18n برای ۱۲۰۷ رشته یکتای رابط در PHP/HTML/JS و ارسال ترجمه کامل انگلیسی `.po`/`.mo` با انتخاب زبان مستقل افزونه (`osh_locale` / فیلتر `osh_plugin_locale`) و جهت RTL/LTR، (۲) بازآرایی `omniseller-hub.php` به هماهنگ‌کننده/ops با ۷ کلاس ماژول (`OSH_Admin_UI`, `OSH_Admin_Products`, `OSH_Admin_Campaigns`, `OSH_Admin_Reports`, `OSH_Admin_Channels`, `OSH_Admin_Operations`, `OSH_Queue`) و کاهش فایل اصلی از ۶٬۱۴۳ به ۱٬۸۷۱ خط، (۳) تکمیل Audit رویدادهای کانال/وضعیت/صف با پاک‌سازی توکن/رمز و نمای ۵۰ رویداد اخیر در صفحه گزارش‌ها. اسکیمای دیتابیس بدون تغییر (`1.13.0`) است.

| لایه | نتیجه |
|---|---|
| Lint + PHPCS متمرکز | **PASS — 27/27** |
| PHPStan سطح ۵ | **PASS — ۰ خطا** |
| PHPUnit unit (شامل `I18nTest`, `ArchitectureRefactorTest`, `AuditMetadataTest`) | **PASS — 49 تست، 4325 assertion** |
| Legacy unit | **PASS — ۵ فایل، 95 بررسی، ۰ شکست** |
| PHPUnit integration | **PASS — 31 تست، 403 assertion** |
| WP-CLI integration (شامل `audit`) | **PASS — 31 مجموعه، 610 بررسی، ۰ شکست** |
| Browser Chromium/CDP | **PASS — 56/56 (+1 شرطی Skip)** |
| POT/PO/MO | **PASS — 1207 رشته؛ 1207/1207 ترجمه انگلیسی** |
| رندر انگلیسی/فارسی | **PASS — LTR/en-US و RTL/fa** |
| ساخت بسته Runtime | **PASS — `build/omniseller-hub-1.15.0.zip`، 39 فایل، 463,028 بایت، SHA-256: `27414ec1776cd2f439c9788783f9ae172470e89d1b67a6c51f7961bd15329e4e`** |
| محدودیت‌های بیرونی | Staging/Production، سرویس‌های زنده، حداقل نسخه‌ها، امنیت/دسترس‌پذیری مستقل و Release **NOT TESTED/BLOCKED** |

جزئیات کامل در `PRODUCT-COMPLETION-REPORT.md`، `omniseller-hub/docs/ARCHITECTURE.md`، `TESTING.md` و `KNOWN_LIMITATIONS.md`.

## به‌روزرسانی فاز ۱۰ — ۱۸ دسامبر ۲۰۲۶ (نسخه 1.15.0)

فاز ۱۰ بسته‌بندی آماده فروش را کامل کرد: README حرفه‌ای فارسی، `CHANGELOG.md`، مجوز کامل GPLv2 در ریشه و افزونه، راهنمای کاربر و راهنمای توسعه‌دهنده/انتشار، زیرساخت i18n با `load_plugin_textdomain` و قالب `languages/omniseller-hub.pot` (۵۲ رشته) همراه با اسکریپت قطعی تولید/بررسی، اسکریپت ساخت ZIP قطعی با الزام `LICENSE` و POT و حذف فایل‌های توسعه/مستندات از بسته، گردش‌کار `.github/workflows/release.yml`، و تست واحد `PackagingAndReleaseTest.php`. نسخه افزونه به `1.15.0` رسید؛ اسکیمای دیتابیس روی `1.13.0` بدون تغییر ماند و منطق قیمت‌گذاری/موجودی/صف/کانال/گزارش تغییر نکرد.

### نتیجه اجرای محلی فاز ۱۰

محیط: Termux، PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB محلی، نصب دورانداختنی `runtime/ci-repro` و سایت محلی `http://127.0.0.1:8097`.

| لایه | دستور | نتیجه |
|---|---|---|
| Lint PHP + JS + PHPCS متمرکز | `bash bin/lint.sh` | **PASS — ۲۰/۲۰** |
| تحلیل ایستا PHPStan سطح ۵ با هدف PHP 8.0 | `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist` | **PASS — ۰ خطا** (هشدار بارگذاری افزونه turbo فقط محیط Termux است) |
| بررسی نحو PHP 8.0 همه فایل‌های PHP افزونه/تست | `vendor/bin/php-parse --version=8.0` | **PASS — ۸۱ فایل، ۰ خطا** |
| بررسی POT | `php bin/build-pot.php --check` | **PASS — ۵۲ رشته، فایل به‌روز** |
| PHPUnit واحد | `vendor/bin/phpunit --configuration phpunit.xml.dist` | **PASS — ۴۲ تست، ۵۲۳ assertion** |
| تست واحد قدیمی بدون وابستگی | `bash bin/run-legacy-unit-tests.sh` | **PASS — ۵ فایل، ۹۵ بررسی، ۰ شکست** |
| PHPUnit یکپارچه با کتابخانه تست WordPress | `vendor/bin/phpunit --configuration phpunit-integration.xml.dist` | **PASS — ۳۱ تست، ۴۰۳ assertion** |
| مجموعه‌های WP-CLI (قدیمی، HPOS فعال) | `run-integration.sh` | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| Browser Chromium/CDP | `cdp-smoke.mjs` | **PASS — ۵۶/۵۶ بررسی** (۱ گروه شرطی SKIP: کاتالوگ کمتر از دو صفحه)، بدون خطای PHP/JS/شبکه |
| ساخت بسته Runtime | `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.15.0.zip`، ۳۰ فایل Runtime، ۳۴۷٬۰۴۱ بایت، SHA-256: `a92f3d30bd111d887b166bbc2954652e1d248b256876f411bab41d30da2edfe9`** |
| نصب واقعی ZIP از فرم مدیریت وردپرس | Chromium/CDP روی `runtime/ci-repro` (`plugin-install.php?tab=upload`) | **PASS — پیام نصب و فعال‌سازی موفق، ۳۰ فایل نصب‌شده با SHA-256 یکسان با ZIP، نسخه 1.15.0/DB 1.13.0، ۲۱ جدول، ۴ قالب، ۳ کانال، بدون خطای کنسول/شبکه؛ browser smoke ۵۶/۵۶ و WP-CLI ۳۰/۶۰۰/۰ روی بسته نصب‌شده PASS** (نصب روی Staging/Production مالک NOT TESTED) |
| گردش‌کار انتشار GitHub Actions | `.github/workflows/release.yml` | **NOT TESTED — Tag/Push/Release انجام نشد؛ ساختار فقط توسط تست واحد بررسی شد** |

### ماتریس پوشش فاز ۱۰

| حوزه | تست | وضعیت |
|---|---|---|
| README حرفه‌ای و لینک‌ها | `PackagingAndReleaseTest.php` | PASS — بخش‌های معرفی/امکانات/پیش‌نیازها/نصب/پیکربندی/عیب‌یابی/سوالات متداول/مجوز و وجود همه فایل‌های لینک‌شده |
| مجوز | `PackagingAndReleaseTest.php` + بررسی ZIP | PASS — متن GPLv2 یکسان در `LICENSE` و `omniseller-hub/LICENSE`، `License: GPLv2 or later` در `readme.txt`، `GPL-2.0-or-later` در `composer.json`، حضور `omniseller-hub/LICENSE` در ZIP |
| نسخه و تغییرات | `PackagingAndReleaseTest.php` + `test-release.php` | PASS — تطابق هدر/`OSH_VERSION`/`Stable tag`/Changelog/`Upgrade Notice`/`CHANGELOG.md` و نسخه اسکیما `1.13.0` ≤ نسخه افزونه |
| i18n و POT | `PackagingAndReleaseTest.php` + `bin/build-pot.php --check` | PASS برای بارگذاری Text Domain و ۵۲ رشته استخراج‌شده (منو/پوسته/لینک پرش/تم/جمع‌کردن/بخش‌های راهنما)؛ ترجمه کامل همه رشته‌های تاریخی و فایل‌های `.po`/`.mo` وجود ندارد و **NOT TESTED** برای ترجمه واقعی |
| ساخت بسته قطعی و بهداشت بسته | `bash bin/build-plugin.sh` + نصب واقعی از مدیریت وردپرس | PASS — ZIP قابل‌تکرار با ۳۰ فایل، checksum، بررسی `testzip()`، حضور `LICENSE` و `languages/omniseller-hub.pot`، نبود `tests/`/`docs/`/`vendor/`/`dist/`/`build/`/`*.md`/`*.zip`/`*.sha256`؛ خروجی `assets/fonts/README.md` حذف شد. بارگذاری واقعی همان ZIP از فرم «افزونه‌ها → افزودن → بارگذاری» در Chromium/CDP روی نصب دورانداختنی **PASS** شد (۳۰ فایل یکسان، فعال‌سازی موفق، ۲۱ جدول/۴ قالب/۳ کانال، browser ۵۶/۵۶ و WP-CLI ۳۰/۶۰۰/۰)؛ نصب روی Staging/Production مالک **NOT TESTED** |
| گردش‌کار انتشار | `PackagingAndReleaseTest.php` | PASS ایستا — تریگر تگ `v*`/`workflow_dispatch`، تطابق نسخه، `composer check`، بررسی checksum/ZIP/memberها و `gh release create`؛ اجرای واقعی GitHub Actions **NOT TESTED** |
| مستندات کاربر/توسعه‌دهنده | `PackagingAndReleaseTest.php` | PASS — پوشش موضوعات الزامی `USER-GUIDE.md` و `DEVELOPER.md` و ذکر صریح موارد `NOT TESTED` |
| حفظ رفتار محصول و تست‌های قبلی | همه لایه‌های بالا | PASS — منطق محصول/UI/عملکرد بدون تغییر؛ تست‌های فاز ۱ تا ۹ و assertهای ثابت همگی سبز ماندند؛ `dist/` و گزارش‌های تاریخی و `SECURITY_AUDIT.md` دست‌نخورده |

بخش‌های پایین‌تر سابقه مراحل قبل‌اند؛ اعداد جدول آن‌ها مربوط به تاریخ همان اجرا است.

## به‌روزرسانی فاز ۹ — ۱۸ دسامبر ۲۰۲۶ (نسخه 1.14.0)

فاز ۹ رابط کاربری را یکدست کرد: توکن‌های طراحی و کامپوننت‌های مشترک در `assets/admin.css`، حذف کامل `style=`/`onclick=`/`onsubmit=`/`<script>` inline از `omniseller-hub.php`، حالت تیره با `prefers-color-scheme` و انتخاب دستی ذخیره‌شده، RTL منطقی و ریسپانسیو دسکتاپ/تبلت/موبایل، حالت‌های خالی/لودینگ/خطا/موفقیت، و بهبود دسترس‌پذیری. گزارش کامل و ۱۲ اسکرین‌شات قبل/بعد در `docs/UI-REVIEW.md` و `docs/ui-screenshots/` ثبت شده‌اند. اسکیمای دیتابیس روی `1.13.0` ثابت ماند چون تغییر فاز فقط UI است.

### نتیجه اجرای محلی فاز ۹

محیط: Termux، PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB محلی، نصب دورانداختنی `runtime/ci-repro` و سایت محلی `http://127.0.0.1:8097`.

| لایه | دستور | نتیجه |
|---|---|---|
| Lint PHP + JS + PHPCS متمرکز | `bash bin/lint.sh` | **PASS — ۲۰/۲۰** |
| تحلیل ایستا PHPStan سطح ۵ با هدف PHP 8.0 | `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist` | **PASS — ۰ خطا** (هشدار بارگذاری افزونه turbo فقط مربوط به محیط Termux است) |
| بررسی نحو PHP 8.0 همه فایل‌های PHP افزونه/تست | `vendor/bin/php-parse --version=8.0` | **PASS — ۸۰ فایل، ۰ خطا** |
| PHPUnit واحد | `vendor/bin/phpunit --configuration phpunit.xml.dist` | **PASS — ۳۳ تست، ۲۹۶ assertion** |
| تست واحد قدیمی بدون وابستگی | `bash bin/run-legacy-unit-tests.sh` | **PASS — ۵ فایل، ۰ شکست** |
| PHPUnit یکپارچه با کتابخانه تست WordPress | `vendor/bin/phpunit --configuration phpunit-integration.xml.dist` | **PASS — ۳۱ تست، ۴۰۳ assertion** |
| مجموعه‌های WP-CLI (قدیمی، HPOS فعال) | `run-integration.sh` | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| Browser Chromium/CDP | `cdp-smoke.mjs` | **PASS — ۵۶/۵۶ بررسی** (۱ گروه شرطی SKIP: کاتالوگ کمتر از دو صفحه)، بدون خطای PHP/JS/شبکه |
| اسکرین‌شات قبل/بعد | `capture-ui.mjs` | **PASS — ۱۲ تصویر** (۶ قبل، ۶ بعد: دسکتاپ داشبورد/قیمت/همگام‌سازی/گزارش، موبایل قیمت، تیره داشبورد) |
| ساخت بسته Runtime | `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.14.0.zip`، ۲۹ فایل Runtime، ۳۳۷۲۳۴ بایت، SHA-256: `bed64c1a5eb564cfba9a71ead2bf3445501d004914526810dedf0e7482beb25e`** |
| CI روی Pull Request | `.github/workflows/tests.yml` | **NOT TESTED پس از این تغییرات** — push انجام نشده است |

### ماتریس پوشش فاز ۹

| حوزه | تست | وضعیت |
|---|---|---|
| توکن‌ها، حالت تیره، کامپوننت‌های حالت و RTL/ریسپانسیو | `tests/phpunit/unit/UiDesignSystemTest.php` | PASS — وجود توکن‌ها/پالت تیره/نقاط شکست/reduced-motion/forced-colors/focus-visible؛ نبود `style`/`onclick`/`onsubmit`/`<script>` inline در PHP و بررسی نشانگرهای رفتاری `admin.js` |
| رندر واقعی رابط و پیام‌ها | `tests/phpunit/integration/UiRenderingTest.php` | PASS — لینک پرش، `<main>`، `dir="rtl"`، دکمه تم با `aria-pressed`، حالت خالی راهنما، نقش/`aria-live` پیام‌ها و escape خروجی |
| تعامل مرورگر | `omniseller-hub/tests/browser/cdp-smoke.mjs` | PASS — ۵۶/۵۶؛ شامل پرش به محتوا، `aria-current`، صفر بودن استایل/هندلر inline، تغییر/ماندگاری تم، جست‌وجوی راهنما و حالت خالی، و لودینگ/نتیجه انتخابگر محصول |
| حفظ محدودیت‌های فاز ۸ | `PerformanceMetadataTest.php` + تست‌های مرورگر | PASS — سه وزن فونت Vazirmatn، نبود Medium/وزن ۵۰۰، لوگو/شعار/شعاع پنل/آمار موبایل دوستونه/بدون سرریز افقی حفظ شد |
| بازبینی کامل WCAG AA، صفحه‌خوان، مرورگر غیر Chromium | — | **NOT TESTED** |

بخش‌های پایین‌تر سابقه مراحل قبل‌اند؛ اعداد جدول آن‌ها مربوط به تاریخ همان اجرا است.

## به‌روزرسانی فاز ۸ — ۱۸ دسامبر ۲۰۲۶ (نسخه 1.13.0)

فاز ۸ عملکرد و مقیاس را تکمیل کرد: اهداف/پیش‌نمایش کمپین، پیش‌نمایش قیمت، کاتالوگ و فهرست عملیات از N+1 پاک شدند، پیش‌نمایش خشک پس از سقف ۵۰۰ ردیف متوقف می‌شود، صفحه‌بندی اهداف/پیش‌نمایش قیمت قطعی شد، ایندکس‌های ترکیبی نسخه‌دار `1.13.0` اضافه شدند، وزن ۵۰۰ بلااستفاده فونت حذف و تصاویر پیش‌نمایش Lazy شدند. اعداد Before/After در `docs/PERFORMANCE.md` ثبت شده‌اند. بخش‌های پایین‌تر سابقه مراحل قبل‌اند؛ اعداد جدول آن‌ها مربوط به تاریخ همان اجرا است.

### نتیجه اجرای محلی فاز ۸

محیط: Termux، PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB محلی، نصب دورانداختنی `runtime/ci-repro` و بنچمارک جدا `osh_perf_test`.

| لایه | دستور | نتیجه |
|---|---|---|
| Lint PHP + JS + PHPCS متمرکز | `bash bin/lint.sh` | **PASS** |
| تحلیل ایستا PHPStan سطح ۵ با هدف PHP 8.0 | `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist` | **PASS — ۰ خطا** (هشدار بارگذاری افزونه turbo فقط مربوط به محیط Termux است) |
| بررسی نحو PHP 8.0 همه فایل‌های PHP افزونه/تست | `vendor/bin/php-parse --version=8.0` | **PASS — ۷۸ فایل، ۰ خطا** |
| PHPUnit واحد | `vendor/bin/phpunit --configuration phpunit.xml.dist` | **PASS — ۲۷ تست، ۲۱۵ assertion** |
| تست واحد قدیمی بدون وابستگی | `bash bin/run-legacy-unit-tests.sh` | **PASS — ۵ فایل، ۰ شکست** |
| PHPUnit یکپارچه با کتابخانه تست WordPress | `vendor/bin/phpunit --configuration phpunit-integration.xml.dist` | **PASS — ۲۹ تست، ۳۸۹ assertion** |
| مجموعه‌های WP-CLI (قدیمی، HPOS فعال) | `run-integration.sh` | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| بنچمارک Before/After | `osh-perf-runtime` + `osh_perf_test` | **PASS — اعداد کامل در `docs/PERFORMANCE.md`؛ `price_preview` ۴۹۰→۴۵ Query (۹۲٫۴٪−)، `campaign_targets` ۲۰٬۴۰۶→۳۰۹ Query (۸۴٪−)، `campaign_preview` ۳۳۶→۱۵ Query؛ ۰ تغییر معنایی در خروجی کمپین** |
| ساخت بسته Runtime | `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.13.0.zip`، ۲۹ فایل Runtime، ۳۳۲۴۲۰ بایت، SHA-256: `8eaea83039d7b276bc2fc0903992a416a11ce882d6e67196446ab570a46cab01`** |
| اجرای تازه Browser/CDP | `cdp-smoke.mjs` | **BLOCKED/NOT TESTED در این محیط** — هارنس محلی CDP/headless با `ERR_CONNECTION_REFUSED`؛ تست مرورگر از ۴ وزن فونت به ۳ وزن به‌روزرسانی شد اما اجرای تازه انجام نشد |
| CI روی Pull Request | `.github/workflows/tests.yml` | **NOT TESTED پس از این تغییرات** — push انجام نشده است |

### ماتریس پوشش فاز ۸

| حوزه | تست | وضعیت |
|---|---|---|
| Query bounds و N+1 | `PerformanceTest.php` + `PerformanceMetadataTest.php` + `test-remediation-queries.php` | PASS — ترتیب/کش/سقف Query در `targetKeys()` و `applyPriceBatch()`؛ static assertions قبلی (`osh_method_body()`، `'paginate' => true`، `osh_campaign_max_target_pages`، `osh_reconcile_page_size`، `data-osh-filter-select`) حفظ شدند |
| ایندکس و Migration | `PerformanceTest.php` + بنچمارک `osh_perf_test` | PASS محلی — ستون‌های واقعی `SHOW INDEX` و ارتقای `1.12.0→1.13.0`؛ انتخاب ایندکس روی حجم بزرگ Production NOT TESTED |
| دارایی‌ها و Lazy Loading | `PerformanceMetadataTest.php` + `test_admin_assets_are_conditionally_enqueued` | PASS — ۳ فونت وزن ۴۰۰/۶۰۰/۷۰۰، نبود فایل Medium، بارگذاری شرطی دارایی‌ها، `loading="lazy" decoding="async"`؛ مرورگر واقعی NOT TESTED |

### محدودیت‌های فاز ۸ (صادقانه)

- بنچمارک فقط روی Fixture محلی Termux/MariaDB است؛ Production، بار همزمان واقعی، Object Cache خارجی، افزونه‌های شخص ثالث، MySQL نسخه متفاوت و Core Web Vitals واقعی **NOT TESTED** است.
- انتخاب ایندکس‌ها توسط بهینه‌ساز تضمین‌شده نیست؛ در Fixture محلی Query با `batch_id LIKE 'cmp_%'` ایندکس `batch_id` را انتخاب کرد.
- اجرای واقعی روی حداقل نسخه‌های PHP 8.0/WordPress 6.0/WooCommerce 8.0، ارسال زنده کانال‌ها، Cron/Action Scheduler روی هاست واقعی، Uninstall روی Production، مرورگرهای غیر Chromium و اجرای واقعی GitHub Actions **NOT TESTED/BLOCKED** است.



## به‌روزرسانی فاز ۷ — ۱۸ دسامبر ۲۰۲۶ (نسخه 1.12.0)

فاز ۷ سازگاری و پایداری را تکمیل کرد: اهداف PHP 8.0/WordPress 6.0/WooCommerce 8.0 در PHPStan اعمال شد، هشدارهای فایل‌سیستم در اعتبارسنجی رسانه حذف شد، `meta_query` ناسازگار WooCommerce 9.2+ از صفحه سفارش‌ها برداشته شد و حالت‌های خطای شبکه/پاسخ خالی/API تعریف و تست شدند. بخش‌های پایین‌تر سابقه مراحل قبل‌اند؛ اعداد جدول آن‌ها مربوط به تاریخ همان اجرا است.

### نتیجه اجرای محلی فاز ۷

محیط: Termux، PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB محلی، نصب دورانداختنی `runtime/ci-repro`.

| لایه | دستور | نتیجه |
|---|---|---|
| Lint PHP + JS + PHPCS متمرکز | `bash bin/lint.sh` | **PASS** |
| تحلیل ایستا PHPStan سطح ۵ با هدف PHP 8.0 | `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist` | **PASS — ۰ خطا** (هشدار بارگذاری افزونه turbo فقط مربوط به محیط Termux است) |
| بررسی نحو PHP 8.0 همه فایل‌های PHP افزونه/تست | `vendor/bin/php-parse --version=8.0` | **PASS — ۷۶ فایل، ۰ خطا** |
| PHPUnit واحد | `vendor/bin/phpunit --configuration phpunit.xml.dist` | **PASS — ۲۴ تست، ۱۹۴ assertion** |
| تست واحد قدیمی بدون وابستگی | `bash bin/run-legacy-unit-tests.sh` | **PASS — ۵ فایل، ۰ شکست** |
| PHPUnit یکپارچه با کتابخانه تست WordPress (ذخیره‌سازی Legacy) | `vendor/bin/phpunit --configuration phpunit-integration.xml.dist` | **PASS — ۲۵ تست، ۳۵۴ assertion** |
| مجموعه‌های WP-CLI (قدیمی، HPOS فعال) | `run-integration.sh` | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| بررسی صفحه سفارش‌ها/منبع در هر دو حالت | `wp eval-file` روی HPOS فعال و Legacy | **PASS در هر دو حالت — بدون هشدار؛ ذخیره متادیتا در HPOS فقط از CRUD** |
| ساخت بسته Runtime | `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.12.0.zip`، ۳۰ فایل Runtime، ۳۸۱۶۴۱ بایت، SHA-256: `a3c53ec5d93a0a7fb860c95f577cb33666bda812e841bda5549579b47469dbc6`** |
| اجرای تازه Browser/CDP | `cdp-smoke.mjs` | **BLOCKED/NOT TESTED در این محیط** — هارنس محلی CDP/headless با `ERR_CONNECTION_REFUSED`؛ تغییر UI در فاز ۷ انجام نشد |
| CI روی Pull Request | `.github/workflows/tests.yml` | **NOT TESTED پس از این تغییرات** — push انجام نشده است |

### ماتریس پوشش فاز ۷

| حوزه | تست | وضعیت |
|---|---|---|
| اهداف سازگاری | `CompatibilityTargetsTest.php` | PASS — اهداف اعلام‌شده، `phpVersion: 80000` و نبود فراخوانی‌های `@filesize/@getimagesize/@fopen` در رسانه |
| HPOS/Legacy و گزارش | `CompatibilityReliabilityTest.php` + `test-orders.php` + `test-tracking.php` + `test-phase7b.php` | PASS محلی در Legacy و HPOS؛ مهاجرت داده و نسخه‌های قدیمی WooCommerce NOT TESTED |
| حالت‌های خطای شبکه/API | `CompatibilityReliabilityTest.php` + `test-phase7a.php` + `test-queue.php` | PASS با HTTP جعلی: `WP_Error`/Timeout/قطع اتصال/پاسخ خالی/JSON نامعتبر/HTTP 0,408,5xx → `unknown` بدون Retry؛ Envelope `ok:false` با 400/429/500، `Retry-After` بدنه/هدر عددی/آرایه‌ای، Redact توکن، متن امن UTF-8؛ API واقعی NOT TESTED/BLOCKED |
| هشدارهای فایل‌سیستم | `TemplatesAndMediaTest.php` + `test-media.php` + `CompatibilityTargetsTest.php` | PASS؛ هشدار/DEPRECATION فعلی PHP/وردپرس محلی دیده نشد؛ افزونه‌های شخص ثالث و PHP/WordPress قدیمی‌تر NOT TESTED |

### محدودیت‌های فاز ۷ (صادقانه)

- اجرای واقعی روی حداقل نسخه‌های PHP 8.0، WordPress 6.0 و WooCommerce 8.0 و همچنین WooCommerce 9.x **NOT TESTED** است؛ فقط تحلیل ایستا/Parser PHP 8.0 و اجرای محلی PHP 8.5.13/WP 7.2/WC 11.3.2 انجام شد.
- ارسال واقعی تلگرام/بله، Rate Limit واقعی، SMTP واقعی، Checkout/پرداخت واقعی و هشدارهای افزونه‌های شخص ثالث **NOT TESTED/BLOCKED** است.
- صفحه سفارش‌ها با فیلتر منبع حداکثر ۱۰۰۰ سفارش اخیر را در ۱۰ صفحه اسکن می‌کند؛ داده واقعی بیش از این سقف و عملکرد آن روی حجم بالا NOT TESTED است.
- مهاجرت HPOS↔Legacy، Uninstall روی Production، مرورگرهای غیر Chromium، دسترس‌پذیری کامل و اجرای واقعی GitHub Actions **NOT TESTED** است.


## به‌روزرسانی فاز ۵ — ۱۸ دسامبر ۲۰۲۶ (نسخه 1.12.0)

فاز ۵ ساختار تست را استاندارد کرد: PHPUnit واحد و یکپارچه با `wp-phpunit/wp-phpunit` در کنار مجموعه‌های قدیمی بدون وابستگی و WP-CLI اضافه شد، PHPStan سطح ۵ و PHPCS با مجموعه متمرکز فعال شد، CI کامل (`lint + analyse + unit + integration + build`) اضافه شد و بسته Runtime قطعی با checksum ساخته می‌شود. بخش‌های پایین‌تر سابقه مراحل قبل‌اند؛ اعداد جدول آن‌ها مربوط به تاریخ همان اجرا است.

### نتیجه اجرای محلی فاز ۵

محیط: Termux، PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB محلی، نصب دورانداختنی `runtime/ci-repro`.

| لایه | دستور | نتیجه |
|---|---|---|
| Lint PHP + JS + PHPCS متمرکز | `composer lint` | **PASS** |
| تحلیل ایستا PHPStan سطح ۵ | `composer analyse` | **PASS — ۰ خطا** (هشدار بارگذاری افزونه turbo فقط مربوط به محیط Termux) |
| PHPUnit واحد | `composer test:unit` | **PASS — 5 فایل، 20 تست، 174 assertion** |
| تست واحد قدیمی بدون وابستگی | `composer test:legacy-unit` | **PASS — 5 فایل، 95 بررسی، ۰ شکست** |
| PHPUnit یکپارچه با کتابخانه تست WordPress | `composer test:integration` | **PASS — 18 تست، 217 assertion** |
| مجموعه‌های WP-CLI (قدیمی) | `run-integration.sh` | **PASS — 30 مجموعه، 595 بررسی، ۰ شکست** |
| ساخت بسته Runtime | `composer build` | **PASS — `build/omniseller-hub-1.12.0.zip`، 30 فایل Runtime، checksum SHA-256 معتبر** |
| اجرای تازه Browser/CDP | `cdp-smoke.mjs` | **NOT TESTED در فاز ۵** — هارنس محلی headless/CDP با `ERR_CONNECTION_REFUSED`؛ فقط CI تاریخی دارد و مرحله CI حفظ شده است |
| CI روی Pull Request | `.github/workflows/tests.yml` | **پیکربندی‌شده برای اجرا روی هر push/PR؛ اجرای واقعی GitHub Actions از این محیط بدون push قابل تأیید نیست** |

### ماتریس پوشش مسیرهای حساس P0 (فاز ۵)

| مسیر حساس | تست PHPUnit / لایه | سناریوهای پوشش‌داده‌شده | وضعیت |
|---|---|---|---|
| **دسترسی و امنیت** | `SecurityAccessTest.php` + `test-security.php` + `test-remediation-misc.php` | رد غیرمجاز/نقش Subscriber، nonce نامعتبر، بررسی static همه هندلرهای `admin_post_osh_*` برای عبور از `guard()`، بررسی nonce/capability در AJAX، sanitize ورودی، رد رمز plaintext قدیمی، صفحه‌بندی Queryها | PASS |
| **پرداخت/سفارش و موجودی** | `InventoryOrdersTest.php` + `test-orders.php` + `test-reservations.php` + `test-allocations.php` | کاهش موجودی ساده/Variation یک‌بار برای سفارش پرداخت‌شده، بازگردانی با لغو، رزرو idempotent، آزادسازی جزئی/کامل، آزادسازی hold با بازپرداخت جزئی، reconcile hold اصلی | PASS محلی؛ **درگاه پرداخت/Checkout واقعی NOT TESTED** |
| **صف، تسک و خطا** | `QueueProcessingTest.php` + `test-queue.php` + `test-queue-concurrency.php` + `test-automation-concurrency.php` | خطای 429 → retry → موفق بدون ارسال تکراری، اقدام ناشناخته، به‌تعویق‌افتاده/Dead Letter batch و جلوگیری از تاریخچه تکراری، تسک پایدار با cursor، بازیابی lease کهنه، عدم replay، هم‌زمانی claim | PASS محلی؛ **API واقعی کانال‌ها NOT TESTED/BLOCKED** |
| **حذف/ویرایش داده** | `MessageDeletionTest.php` + `test-delete-message.php` + `test-media.php` + `test-templates.php` | حذف پیام منتشرشده تلگرام/بله با شناسه ذخیره‌شده، Idempotency، محصول هرگز منتشرنشده بدون job/HTTP، خطای حذف و retry فقط مدیر مجاز با nonce معتبر، محدودیت ویرایش پیام/رسانه و جلوگیری از ارسال جایگزین خودکار | PASS با HTTP جعلی؛ **حذف/ویرایش واقعی کانال NOT TESTED/BLOCKED** |
| **قیمت و اعتبارسنجی** | `PricingValidationTest.php` + `PricingTest.php` + `test-completion.php` + `test-remediation-queries.php` | رد مبلغ/دسته نامعتبر، الزام پیش‌نمایش منطبق، اعمال batch و تاریخچه، اولویت و tie-break قواعد قیمت | PASS |
| **اتوماسیون و اعلان‌ها** | `AutomationNotificationsTest.php` + `test-remediation-automation.php` + `test-phase7a.php` + `ReportsTest.php` | Soft-block با حفظ قیمت/مالکیت و عدم انتشار، آزادسازی با بازیابی موجودی، عدم تکرار Audit، dedupe/cooldown، شمارش جداگانه خطا، retry/backoff تا `failed` نهایی، ثبت `accepted` با `transport_accepted=true` و `delivery_confirmed=false` | PASS با Mock ایمیل/HTTP؛ **SMTP و صندوق ورودی واقعی NOT TESTED/BLOCKED** |
| **گزارش و شفافیت** | `ReportsTest.php` + `test-phase7b.php` | مرز روز محلی/UTC/DST، نگاشت صادقانه وضعیت اعلان، تفکیک سفارش دارای منبع از «نامشخص»، سقف/ناقص‌بودن گزارش و چرخه کمپین | PASS |
| **ساخت و انتشار بسته** | `bin/build-plugin.sh` + `test-release.php` | هم‌راستایی نسخه/ثابت/readme/اسکیما، ZIP قطعی فقط با فایل Runtime، بررسی نبود تست/مستندات/vendor، بررسی سلامت آرشیو و checksum، دست‌نخورده‌ماندن `dist/` قدیمی | PASS |

### محدودیت‌های فاز ۵ (صادقانه)

- ارسال واقعی تلگرام/بله، تحویل واقعی ایمیل/SMTP، پرداخت/Checkout واقعی، کرون/Action Scheduler روی هاست واقعی و اجرای Uninstall روی سایت Production **BLOCKED/NOT TESTED** است؛ تست‌ها فقط Mock محلی/HTTP جعلی دارند.
- اجرای واقعی GitHub Actions پس از push قابل مشاهده است؛ این محیط فقط lint/tests/build را محلی اجرا کرده است. push انجام نشد.
- حداقل نسخه‌های PHP 8.0، WordPress 6.0 و WooCommerce 8.0 **NOT TESTED** است؛ ابزار PHPUnit 10.5 حداقل PHP 8.1 دارد و CI فقط PHP 8.1/8.3 را اجرا می‌کند.
- استاندارد کامل WordPress/WPCS تمیز نیست (کد قدیمی سبک/SQL)؛ فقط مجموعه متمرکز `phpcs.xml.dist` PASS است.
- مهاجرت HPOS↔Legacy، مرورگرهای غیر Chromium، دسترسی‌پذیری کامل، بازبینی امنیتی مستقل و Rate limit واقعی سرویس‌ها **NOT TESTED** است.
- تست مرورگر تازه در فاز ۵ اجرا نشد (خطای محیط محلی CDP/headless)؛ فقط پیکربندی CI و سابقه تاریخی موجود است.


## به‌روزرسانی تکمیل — ۱۶ دسامبر ۲۰۲۶ (نسخه 1.11.0)

اجرای محلی روی `runtime/ci-repro` (PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB):

| لایه | نتیجه |
|---|---|
| Lint PHP همه فایل‌ها | PASS |
| Unit tests | ۵ فایل / ۹۵ بررسی PASS |
| Integration (HPOS فعال) | ۲۶ مجموعه / ۵۴۴ بررسی PASS |
| Integration (HPOS غیرفعال/Legacy با `OSH_EXPECT_LEGACY_ORDERS=1`) | ۲۶ مجموعه / ۵۴۴ بررسی PASS |
| Browser Chromium/CDP | ۵۰/۵۰ بررسی PASS بدون خطای PHP/JS/شبکه |
| Uninstall مخرب + بازگردانی پشتیبان روی نصب دورانداختنی | PASS (۱۹ جدول و همه گزینه/Transient/Meta/Action پاک شد؛ بازگردانی کامل دامپ) |
| نصب تمیز از ZIP روی سایت با اسکیمای حذف‌شده | PASS (فعال 1.11.0 + ۱۹ جدول + ۴ قالب سیستمی + پیش‌فرض ۱/۱ + ۳ کانال؛ ۱۵۵/۱۵۵ بررسی چرخه عمر) |
| CI (GitHub Actions) | روی هر Push اجرا می‌شود: PHP 8.1/8.3 lint+unit و WordPress integration + Chromium browser؛ نتایج در صفحه Actions و `PROJECT_TEST_MATRIX.md` ثبت می‌شود |
| ساده‌سازی UX (منوی ۶ بخشی، حذف بازار/ارز، پیش‌نمایش اجباری، ویزارد کمپین) | ۲۰۲۶-۱۲-۱۶ — واحد ۹۵/۹۵، یکپارچه ۵۰۶/۵۰۶ در هر دو حالت HPOS، مرورگر ۴۷/۴۷، ۱۳ صفحه HTTP 200 بدون هشدار |
| عکس و ویدیوی محصول + رفع خطای انتشار SVG | ۲۰۲۶-۱۲-۱۷ — مجموعه جدید `test-media.php`؛ یکپارچه ۲۶ مجموعه / ۵۴۴ بررسی در هر دو حالت HPOS، مرورگر QA ۵۰/۵۰، لینت ۵۱ فایل PHP بدون خطا؛ تست‌های HTTP جعلی و بدون ارسال زنده |

بخش زیر سابقه Phase 7B است (اعداد جدول «شمارش» مربوط به آن تاریخ است)؛ ردیف‌های ماتریس پوشش که با اجرای تکمیل تغییر کرده‌اند به‌روزرسانی شده‌اند.

---

تاریخ: ۱۵ دسامبر ۲۰۲۶ · نسخه: 1.9.0 · Phase 7B (سابقه) · مبنای ثبت‌شده قبلی: Phase 7A (`0e30b03`)

آخرین اجرای محلی روی نصب دورانداختنی `runtime/ci-repro` (WordPress 7.2، WooCommerce 11.3.2، PHP 8.5.13، MariaDB 13.1.2، HPOS فعال): **PASS**. CI run `49595221487` روی Commit `07e4ef2b51300ffcca349ea54d67823f947b8dbf` نیز در هر سه Job **PASS** شد.

## شمارش

| لایه | Phase 6 | Phase 7A | Phase 7B (فعلی) |
|---|---|---|---|
| Lint همه فایل‌های PHP | PASS | PASS (۳۵ فایل) | **PASS (۳۸ فایل)** |
| JS syntax (`admin.js`، `cdp-smoke.mjs`) | PASS | PASS (۲ فایل) | **PASS (۲ فایل)** |
| تست‌های واحد | ۷۵ | ۷۵ بررسی (۴ فایل) | **۱۰۴ بررسی (۵ فایل؛ شامل `test-reports.php` ۲۹)** |
| تست‌های یکپارچه داخل مخزن | ۱۹۸ در ۱۴ مجموعه | ۲۵۹ بررسی در ۱۵ مجموعه | **۳۰۷ بررسی در ۱۶ مجموعه** |
| تست مرورگر Chromium/CDP | ۲۷ | ۲۸ بررسی PASS + ۱ گروه شرطی SKIP | **۳۰ بررسی PASS + ۱ گروه شرطی SKIP** |
| مجموع بررسی‌های قابل اجرای خودکار (بدون Lint/JS) | ۳۰۰ | ۳۶۲ | **۴۴۱** (۱۰۴ + ۳۰۷ + ۳۰) |

یک گروه شرطی تست مرورگر «ماندگاری انتخاب گروهی» در نصب دورانداختنی به دلیل وجود کمتر از دو صفحه محصول در کاتالوگ SKIP شد. اعداد یکپارچه از اجرای محلی به دست آمده‌اند؛ در CI نسخه‌ها و داده متفاوت‌اند و خروجی واقعی همان اجرا ملاک است.

جزئیات هر ۱۶ مجموعه محلی: activation 22، upgrade 11، phase1 21، phase2 19، phase3 20، phase4 18، phase5 16، phase6 11، phase7a 59، phase7b 48، reservations 5، allocations 11، queue 12، orders 11، security 16، uninstall 7.

## ماتریس پوشش

| حوزه | تست | وضعیت |
|---|---|---|
| فعال‌سازی و ساخت ۱۹ جدول | `test-activation.php` | PASS (۲۴/۲۴) |
| موتور InnoDB برای موجودی | `test-activation.php` | PASS |
| نسخه و checkpoint دیتابیس | `test-activation.php`, `test-upgrade.php` | PASS |
| ارتقای Idempotent، جلوگیری از نزول و Upgrade از checkpoint نسخه ۱.۶.۰ | `test-upgrade.php` | PASS (۱۱/۱۱) |
| منطقه زمانی، زمان‌بندی پایان/لغو/ویرایش، بازار و اولویت قیمت | `test-phase1.php` | PASS (۲۱/۲۱) |
| سفارش دستی Canonical، منبع سفارش، وضعیت کانال و Semantics موجودی | `test-phase2.php` | PASS (۱۹/۱۹) |
| Operation Center، Correlation/Actor، Unknown و تطبیق | `test-phase3.php` | PASS (۲۰/۲۰) |
| Capabilityهای Connector، Sync پیام تلگرام، Dedupe، Idempotency و Unknown | `test-phase4.php` | PASS (۱۸/۱۸) |
| کاتالوگ، انتخاب گروهی، Variation و قیمت کانال/کمپین | `test-phase5.php` | PASS (۱۶/۱۶) |
| Partial SKU، Workspace محصول، عملیات محصول و کمپین Variation | `test-phase6.php` | PASS (۱۱/۱۱) |
| **تست دسترسی تلگرام با HTTP جعلی** (getMe/getChat/getChatMember، کانال/گروه/Restricted، حذف توکن از خطا) | `test-phase7a.php` | PASS (۵۹/۵۹ کل مجموعه) |
| **خطای مبهم HTTP** (5xx/Timeout → unknown بدون Retry، Enqueue تکراری مسدود، 429 با زمان Retry، 400 failed) | `test-phase7a.php` | PASS |
| **مالکیت صریح قیمت کانال** (Apply کمپین/قاعده، Preview، Undo Guard، نمایش Workspace) | `test-phase7a.php` + `phase1/5/6` | PASS |
| **Backfill و Migration 1.9.0** (Schema قدیمی، کمپین/قاعده/دستی، ارجاع کمپین منقضی، Job قدیمی 5xx/429، Idempotency) | `test-phase7a.php` | PASS |
| **پایان کمپین** (بازمحاسبه قاعده فعال، بازگردانی دستی، تغییر خارجی، نبود تاریخچه، تکرار Idempotent) | `test-phase7a.php` | PASS |
| **اعلان واقعی ایمیل و نگاشت صادقانه وضعیت** (attempted/accepted/failed/confirmed/unknown، Audit، UI، ردیف قدیمی) | `test-phase7a.php` + `test-reports.php` + `test-phase7b.php` | PASS |
| **گزارش فروش Canonical WooCommerce** (مرز روز محلی/UTC، DST، وضعیت‌های شامل/خارج، ناخالص/بازپرداخت/خالص، ارزها، HPOS فعال، صفحه‌بندی ۱۰۱ سفارش، سقف ۱۰۰ صفحه/`truncated`، Dedupe) | `test-phase7b.php` + `test-reports.php` | PASS (۴۸/۴۸ کل Phase 7B) |
| **اعتبارسنجی و ایمنی گزارش** (تاریخ نامعتبر، سقف ۳۶۶ روز، کانال خصمانه، Escape، خطای Query پاک‌سازی‌شده، پاسخ بدون `max_num_pages`، ۴۰۳ برای Subscriber) | `test-phase7b.php` + `test-reports.php` | PASS |
| **چرخه کمپین** (running/ended، applied/undone/skipped/failed، مالکیت، شاهد پایان، Unresolved، تاریخچه ناشناخته، ناسازگاری Audit restored/applied، فیلتر کانال، سقف ردیف، حفظ شاهد قدیمی در >۱۰۰۰ Audit، `campaign_failed`) | `test-phase7b.php` + `test-reports.php` | PASS |
| **اعلان‌های Phase 7B** (attempted پیش از wp_mail، accepted فقط با true، failed با خطای پاک‌سازی‌شده، محدودیت ۲۰۰ ردیف، نگاشت legacy) | `test-phase7b.php` + `test-phase7a.php` + `test-reports.php` | PASS |
| قیمت‌گذاری و اولویت قوانین | `test-pricing.php` (واحد) | PASS |
| محاسبات قیمت ارز | `test-pricing.php` (واحد) | PASS |
| Batch و Job Queue | `test-queue.php` | PASS (۱۲/۱۲) |
| Retry، Backoff و Dead Letter | `test-queue.php` | PASS |
| رزرو و آزادسازی موجودی | `test-reservations.php` | PASS (۵/۵) |
| تخصیص موجودی کانال | `test-allocations.php` | PASS (۱۱/۱۱) |
| سفارش ووکامرس، لغو، بازپرداخت جزئی و Marhooi | `test-orders.php` | PASS (۱۱/۱۱) |
| HPOS | `test-orders.php`, `test-phase2.php`, `test-phase7b.php` + همه مجموعه‌ها | **HPOS فعال: PASS · HPOS غیرفعال/Legacy: PASS (هر دو ۲۵ مجموعه / ۵۰۶ بررسی؛ مهاجرت بین حالت‌ها NOT TESTED)** |
| Uninstall و حفظ داده | `test-uninstall.php` + اجرای دورانداختنی مستند | PASS (۱۴/۱۴ + اجرای واقعی حذف با Opt-in روی DB دورانداختنی و بازگردانی کامل پشتیبان) |
| کنترل Nonce و دسترسی، Guard، رمزنگاری، صفحه‌بندی | `test-security.php` | PASS (۱۵/۱۵) |
| بله: ثبت Connector، ذخیره رمزنگاری‌شده، آزمایش اتصال، انتشار/ویرایش، قیمت مستقل و پاک‌سازی کانال منسوخ | `test-bale.php` | PASS (۳۰/۳۰ با HTTP جعلی) |
| قالب‌های انتشار: چهار قالب پیشنهادی، پیش‌فرض مستقل، رندر داده واقعی، حذف خط خالی، متغیر ناشناخته، محدودیت ۱۰۲۴/۴۰۹۶، انتخاب قالب و متن یک محصول، بازگردانی | `test-templates.php` | PASS (۳۶/۳۶) |
| انتساب منبع: لینک دقیق محصول با UTM، پذیرش فقط تلگرام/بله، Session/Cookie، سفارش HPOS/کلاسیک، عدم بازنویسی، ثبت زودهنگام هوک و گزارش تفکیک‌شده | `test-tracking.php` | PASS (۲۵/۲۵) |
| رابط کاربری، RTL، موبایل، فونت، نشت CSS، اتوماسیون/کانال‌ها/قالب‌ها/گزارش‌ها و کوکی منبع | `tests/browser/cdp-smoke.mjs` | PASS (۴۷/۴۷ در اجرای ساده‌سازی UX؛ بدون SKIP) |
| اعتبارسنجی قیمت/کمپین/CSV/تنظیمات Uninstall و هندلرهای واقعی | `test-completion.php` | PASS (۴۷/۴۷) |
| ارسال زنده تلگرام | — | **BLOCKED (توکن/دسترسی)** |
| تحویل زنده بله | — | **BLOCKED (توکن/دسترسی)** |
| مقیاس ۱۰ هزار محصول / ۱۰٬۰۰۰ سفارش گزارش | — | **NOT TESTED (کران منطقی تست شده؛ بنچمارک بار واقعی انجام نشده)** |
| بازبینی امنیتی مستقل | — | **NOT TESTED** |
| Standards وردپرس (PHPCS/WPCS) | — | **NOT TESTED (ابزار نصب نشده)** |
| Action Scheduler روی میزبان واقعی | — | **NOT TESTED** |
| تحویل واقعی ایمیل به صندوق ورودی | — | **NOT TESTED (فقط Mock `wp_mail`)** |
| Fixture واقعی نسخه‌های منتشرشده قدیمی | — | **NOT TESTED (فقط شبیه‌سازی)** |
| مرورگرهای غیر Chromium | — | **NOT TESTED** |
| Checkout و پرداخت واقعی | — | **NOT TESTED** |

## چه چیزی پوشش داده نمی‌شود

- ارسال واقعی شبکه‌ای به کانال‌ها و Telegram API (فقط HTTP جعلی؛ به‌عنوان تست واقعی کانال معرفی نمی‌شود).
- تحویل واقعی ایمیل و رفتار SMTP میزبان (فقط `wp_mail` با فیلتر `pre_wp_mail` Mock شده است)؛ هیچ شاهد تحویل واقعی وجود ندارد.
- مهاجرت داده بین HPOS فعال و Legacy/CPT و داده واقعی نسخه‌های قدیمی (هر دو حالت جداگانه تست شده‌اند).
- بنچمارک بار واقعی گزارش فروش در سقف ۱۰٬۰۰۰ سفارش/بازپرداخت و گزارش کمپین در حجم بالای Audit.
- حذف واقعی داده روی فروشگاه Production (فقط روی DB دورانداختنی با پشتیبان/بازگردانی اجرا شد).
- هم‌زمانی واقعی چند پردازش/میزبان در مجموعه داخلی.
- درگاه پرداخت واقعی و چرخه کامل Checkout.
- داده واقعی نسخه‌های منتشرشده قبلی برای ارتقا.
- گزارش‌های سود/ارزش انبار (قابلیت وجود ندارد) و شمارش کلیک/بازدید؛ فقط سفارش‌های منتسب‌شده به منبع ثبت‌شده گزارش می‌شوند.
- صحت انتساب در Checkout و پرداخت واقعی (فقط سفارش‌سازی واقعی WooCommerce با کوکی Session تست شده است).
- مرورگرهای غیر Chromium.

جزئیات بیشتر در `KNOWN_LIMITATIONS.md`، `docs/PHASE-7B-REPORT.md` و `docs/PHASE-7A-REPORT.md`.
