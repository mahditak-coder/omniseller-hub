# راهنمای تست OmniSeller Hub

**گزارش نهایی‌سازی 1.16.4 — ۲۲ دسامبر ۲۰۲۶:** بازبین مستقل commit `2f3d1b2` دو edge case P2 یافت: محصول حذف‌شده بین HTTP send و ثبت state، و خطای پاک‌سازی active dedupe پس از state موفق. هر دو مسیر اصلاح و regression اضافه شد؛ ممیزی مستقل HEAD `6002904` بدون ایراد مسدودکننده PASS شد؛ M1 (حفظ وضعیت جدیدتر در reconcile) و MINORها اصلاح شدند. اصل Jungle DB در MariaDB فعال پیدا نشد؛ datadir قدیمی شامل چند database بود و به‌دلیل نبود اثبات جداسازی سرویس، راه‌اندازی نشد. dump پیش از 1.16.2 (73 جدول، gzip سالم) در DB کاملاً جدا با نام `osh_qa_1319_recovered_final_20261222` بازیابی شد و clone را باید «بازیابی‌شده از پشتیبان» دانست، نه Jungle اصلی. پیش از نصب روی clone از DB و افزونه 1.16.3 پشتیبان تازه گرفته شد؛ بسته محلی 1.16.4 با WP-CLI نصب شد و DB check موفق بود. نتایج: PHPUnit unit 51/25,398؛ integration 52/826؛ legacy 95؛ WP-CLI integration 31 مجموعه/634؛ concurrency 19/19؛ Chromium/CDP 65/65، صفر خطای کنسول/شبکه؛ lint 26/26؛ PHPStan صفر خطا. کانال‌ها در clone غیرفعال/بدون اعتبارنامه بودند؛ همه درخواست‌های تست پیام با HTTP mock یا guard مسدود شدند و هیچ پیام واقعی ارسال نشد. Test DBهای موقت حذف شدند؛ شمارش‌های clone نهایی با baseline برابر است: 150 محصول، 1 سفارش، 8 کمپین، 6 Job، 136 قیمت کانال، 325 تاریخچه قیمت و 8 batch. Jungle اصلی هنوز 1.16.3 است و نصب مستقیم به‌علت نبود سرویس فعال/DB در دسترس انجام نشده. تلگرام و بله زنده **BLOCKED/NOT TESTED**؛ CI PR #7 سبز است؛ merge/Tag/Release تا مجوز صریح مالک انجام نشده است.


**گزارش رفع ایراد ممیزی مستقل و نسخه 1.16.3 روی Jungle QA (۲۱ دسامبر ۲۰۲۶):** ممیز مستقل نهایی نسخه 1.16.2 را به‌دلیل امکان دورزدن گیت انتشار تکراری پس از خطای همگام‌سازی/حذف (queued/unknown/failed با remote_id باقی‌مانده) رد کرد. در 1.16.3 گیت `publishGate()` هر پیام باقی‌مانده/وضعیت مبهم را تا تطبیق یا حذف مسدود می‌کند و تست‌های رگرسیون به `test-phase7a.php` اضافه شدند. نتایج: unit ۵۱/۲۵۲۹۷، integration ۴۸/۷۶۹، legacy ۳۱ مجموعه/۶۲۶ بررسی (phase7a ۷۰ بررسی)، lint/PHPStan/build PASS؛ بسته `build/omniseller-hub-1.16.3.zip` (۳۸ فایل، 475,148 بایت، SHA-256 `e2f2897add555722f67ec4df8b144c1fff9dd78d04c747c0513d2a155f432431`) ساخته، روی QA نصب و ۳۸ فایل آن هم‌هش شد؛ گیت انتشار با HTTP واقعی روی QA بدون ارسال هیچ پیامی تست شد. تأیید مجدد ممیز مستقل نهایی به‌دلیل محدودیت سهم ارائه‌دهنده **BLOCKED** و تلگرام زنده **BLOCKED** / بله زنده **NOT TESTED** است.


**گزارش QA جامع و نصب نسخه 1.16.2 روی Jungle QA (۲۱ دسامبر ۲۰۲۶):** پیش از تغییرات از دیتابیس `osh_qa_1319` (`osh_qa_1319-pre-1.16.2.sql.gz`، SHA-256 `fea9fde50d23c2e8e03a7eb129bb89795c1a18f2ef7412414e6c798ba36b64f7`) و پوشه افزونه `1.16.1` پشتیبان گرفته شد. بسته Runtime `build/omniseller-hub-1.16.2.zip` (۳۸ فایل، 474,090 بایت، SHA-256 `a0b3179e2ce737611e8b1073d4583c70de124bd78ae36d1cec30b81271e93669`) ساخته و با WP-CLI روی QA نصب/فعال شد؛ هر ۳۸ فایل با ZIP هم‌هش، نسخه فعال `1.16.2` و اسکیمای `1.14.0` تأیید شد. تست‌های unit (۵۱ تست/۲۵۲۷۷ assertion)، integration (۴۸/۷۶۹)، legacy (۳۱ مجموعه/۶۲۱ بررسی)، lint/PHPStan/build، E2E قیمت‌گذاری (۴۳+۱۳)، E2E کمپین (۹۸)، HTTP صفحات مدیریت و گیت‌های Telegram (۲۸) و مرورگر CDP (۶۵/۶۵) PASS شدند. محصولات/دسته‌ها و ردیف‌های آزمایشی حذف و جداول تاریخچه/Audit/صف/عملیات/Action Scheduler و گزینه‌ها به وضعیت پایه بازگردانده شدند. ارسال زنده Telegram به‌دلیل نبود مقصد تستی معتبر **BLOCKED**، Bale زنده **NOT TESTED** و ممیزی مستقل نهایی **BLOCKED** است.


این سند روش اجرای تست‌ها، پیش‌نیازها و محدودیت‌های واقعی را توضیح می‌دهد.

## ۱. خلاصه

| لایه | مسیر | ابزار | نیاز به WordPress | نیاز به دیتابیس |
|---|---|---|---|---|
| Lint | `omniseller-hub/` و `tests/` | `php -l`، `node --check`، PHPCS با قواعد متمرکز | ندارد | ندارد |
| تحلیل ایستا | `omniseller-hub/` (بدون `tests/`) | PHPStan سطح ۵ + stubهای WordPress/WooCommerce | ندارد | ندارد |
| تست واحد PHPUnit | `tests/phpunit/unit/` | PHPUnit 10.5 | ندارد | ندارد |
| تست واحد بدون وابستگی | `omniseller-hub/tests/test-*.php` | PHP خام | ندارد | ندارد |
| تست یکپارچه PHPUnit | `tests/phpunit/integration/` | PHPUnit + `wp-phpunit/wp-phpunit` | دارد (هسته واقعی + WooCommerce) | دارد (DB دورانداختنی) |
| تست یکپارچه WP-CLI | `omniseller-hub/tests/integration/test-*.php` | WP-CLI + PHP خام | دارد | دارد (فقط نسخه دورانداختنی) |
| تست مرورگر | `omniseller-hub/tests/browser/cdp-smoke.mjs` | Node.js + Chromium/CDP | دارد | دارد |
| ساخت بسته | `bin/build-plugin.sh` | Python 3 + PHP | ندارد | ندارد |

## ۲. پیش‌نیازها

- PHP 8.1 یا بالاتر برای ابزارهای توسعه و PHPUnit 10.5 (کد افزونه برای PHP 8.0 اعلام شده، PHPStan با `phpVersion: 80000` اجرا می‌شود و نحو فایل‌ها با Parser حالت PHP 8.0 بررسی می‌شود؛ اما اجرای واقعی افزونه روی PHP 8.0 در این محیط **NOT TESTED** است و CI روی PHP 8.1 و 8.3 اجرا می‌شود).
- Composer 2 برای نصب وابستگی‌های توسعه (`composer install`؛ پوشه `vendor/` در گیت نیست).
- WP-CLI (`wp`) برای مجموعه‌های یکپارچه قدیمی و آماده‌سازی محیط.
- WordPress 6.0+ و WooCommerce 8.0+ (حداقل نسخه‌ها **NOT TESTED**؛ اجرای محلی روی WordPress 7.2 و WooCommerce 11.3.2 بوده است).
- MariaDB یا MySQL برای تست یکپارچه.
- Node.js 18+ برای بررسی نحو JS و تست مرورگر؛ Chromium فقط برای تست مرورگر.
- Python 3 فقط برای ساخت ZIP قطعی (deterministic).

نصب وابستگی‌ها:

```bash
composer install
```

## ۳. Lint و بررسی استانداردها

```bash
composer lint
```

این دستور:

- همه فایل‌های PHP زیر `omniseller-hub/` و `tests/` را با `php -l` بررسی می‌کند؛
- نحو فایل‌های JS/MJS (`assets/admin.js`، `tests/browser/cdp-smoke.mjs`) را با `node --check` بررسی می‌کند؛
- PHPCS را با `phpcs.xml.dist` اجرا می‌کند.

`phpcs.xml.dist` یک مجموعه متمرکز و تمیز شامل قواعد امنیتی/کیفیتی انتخاب‌شده از WPCS است (مانند `SafeRedirect`، `PluginMenuSlug`، `EscapeOutput`، `DontExtract`، `StrictInArray`، `GlobalVariablesOverride`، `DiscouragedFunctions`، `ForbiddenFunctions` و `LineEndings`). استاندارد کامل `WordPress` روی کد قدیمی هزاران هشدار/خطای سبک و SQL دارد و **تمیز نیست**؛ بنابراین ادعای انطباق کامل با WPCS وجود ندارد. دو sniff استفاده از `base64` برای پاکت اعتبارنامه رمزنگاری‌شده به‌صورت مستند از این مجموعه کنار گذاشته شده‌اند (نه برای مبهم‌سازی کد).

## ۴. تحلیل ایستا

```bash
composer analyse
```

PHPStan سطح ۵ با افزونه `szepeviktor/phpstan-wordpress` و stubهای WooCommerce اجرا می‌شود. در این محیط باید حافظه را صریح داد؛ اسکریپت Composer این کار را انجام می‌دهد. `phpstan.neon.dist` هدف `phpVersion: 80000` (PHP 8.0) را اعمال می‌کند. نتیجه مبنای فعلی: بدون خطا. هیچ baseline یا `@phpstan-ignore` برای دور زدن خطا استفاده نشده است.

## ۵. تست‌های واحد

### PHPUnit

```bash
composer test:unit
```

دوازده کلاس در `tests/phpunit/unit/`:

- `PricingTest.php` — قیمت مؤثر، اولویت کمپین/کانال/پایه، specificity و tie-break قواعد.
- `AutomationTest.php` — تصمیم قواعد و محاسبات مرتبط.
- `ReportsTest.php` — نگاشت صادقانه وضعیت اعلان و گزارش.
- `UtilsTest.php` — تاریخ جلالی، منطقه زمانی سایت، ارقام فارسی و تبدیل زمان محلی.
- `TemplatesAndMediaTest.php` — اعتبارسنجی/رندر قالب و قواعد رسانه.
- `CompatibilityTargetsTest.php` — اهداف اعلام‌شده PHP 8.0/WordPress 6.0/WooCommerce 8.0، هدف PHP 8.0 در PHPStan و نبود فراخوانی‌های فایل‌سیستم با `@` در اعتبارسنجی رسانه.
- `PerformanceMetadataTest.php` — سه وزن فونت Vazirmatn و نبود فایل Medium، صفات `loading="lazy" decoding="async"` تصاویر پیش‌نمایش و وجود ایندکس‌های عملکردی اسکیمای `1.13.0` در DDL/Upgrades.
- `UiDesignSystemTest.php` — توکن‌های طراحی، حالت تیره، کامپوننت‌های خالی/لودینگ/خطا/موفقیت، قواعد RTL/ریسپانسیو/reduced-motion/forced-colors، نبود `style`/`onclick`/`onsubmit`/`<script>` inline در مارک‌آپ، قلاب‌های دسترس‌پذیری، `adminBodyClass` و رفتار موردانتظار `admin.js`.
- `PackagingAndReleaseTest.php` (فاز ۱۰) — به‌روزبودن README حرفه‌ای و وجود بخش‌های الزامی/لینک‌های مستندات، یکسان بودن `LICENSE` در ریشه و افزونه و متن GPLv2، هم‌راستایی نسخه هدر/readme/changelog/`CHANGELOG.md` و اسکیما، اتصال `load_plugin_textdomain` و محتوای `languages/omniseller-hub.pot` و اجرای `bin/build-pot.php --check`، الزامات امنیتی اسکریپت ساخت (LICENSE/POT/حذف فایل‌های توسعه) و بررسی ساختار گردش‌کار `.github/workflows/release.yml`.
- `I18nTest.php` (تکمیل محصول) — پوشش کامل PO/MO انگلیسی برای همه رشته‌های POT و نبود متن فارسی در ترجمه‌ها، نبود رشته ثابت فارسی خارج از gettext در PHP runtime، نبود متن فارسی در `admin.js` و اتصال زبان مستقل افزونه (`osh_locale`، `loadTranslations`، `isPluginRtl`، `OSH_L10N`).
- `ArchitectureRefactorTest.php` (تکمیل محصول) — وجود ماژول‌های مستقل ادمین/صف، سبک‌ماندن فایل اصلی، حفظ هوک‌های چرخه عمر/اسکیما/ورودی‌های عمومی و قرارداد Connectorها.
- `AuditMetadataTest.php` (تکمیل محصول) — برچسب ترجمه‌شده برای همه اکشن‌های Audit، وجود پاک‌سازی حساس و رویدادهای جدید کانال/وضعیت/لغو و نمای Audit.

این تست‌ها به WordPress یا دیتابیس نیاز ندارند و در زمان کوتاه اجرا می‌شوند.

### تست‌های واحد قدیمی بدون وابستگی

```bash
composer test:legacy-unit
```

پنج فایل `omniseller-hub/tests/test-release.php`، `test-pricing.php`، `test-automation.php`، `test-reports.php` و `test-utils.php` در مجموع ۹۵ بررسی دارند. هر فایل در پایان می‌نویسد `N checks, M failures` و در صورت شکست با کد خروج غیرصفر خارج می‌شود. این مجموعه حفظ شده است و جایگزین PHPUnit نشده است.

## ۶. تست‌های یکپارچه PHPUnit با کتابخانه تست وردپرس

### چرا و چگونه؟

تست‌های `tests/phpunit/integration/` روی **هسته واقعی WordPress** و **WooCommerce واقعی** با کتابخانه رسمی `wp-phpunit/wp-phpunit` و `WP_UnitTestCase` اجرا می‌شوند. افزونه از همان مسیر `muplugins_loaded` بارگذاری می‌شود. شبکه واقعی استفاده نمی‌شود؛ درخواست‌های HTTP/ایمیل فقط با فیلترهای `pre_http_request` و `pre_wp_mail` شبیه‌سازی می‌شوند و این Mock جایگزین تست زنده سرویس‌ها نیست.

`tests/phpunit/bootstrap-integration.php` فایل موقت `wp-tests-config.php` را در پوشه موقت سیستم می‌سازد تا اعتبارنامه/مسیر محلی در مخزن ذخیره نشود. فقط دیتابیسی با نام شامل `test`، `qa`، `sandbox` یا `ci` پذیرفته می‌شود. جدول‌های تست با پیشوند `wptests_` ساخته می‌شوند و روی دیتابیس دورانداختنی جدا هستند.

### آماده‌سازی محیط دورانداختنی

هرگز روی فروشگاه واقعی اجرا نکنید. یک نصب WordPress + WooCommerce جدا با دیتابیس دورانداختنی آماده کنید (مثلاً همان `runtime/ci-repro` یا نصب CI):

```bash
OSH_TEST_WP_CORE_DIR=/path/to/disposable/wordpress \
OSH_TEST_DB_NAME=osh_phpunit_test \
OSH_TEST_DB_USER=root \
OSH_TEST_DB_PASSWORD= \
OSH_TEST_DB_HOST=127.0.0.1 \
composer test:integration
```

معادل مستقیم:

```bash
php -d memory_limit=512M vendor/bin/phpunit --configuration phpunit-integration.xml.dist
```

نیازهای محیط:

- `OSH_TEST_WP_CORE_DIR`: مسیر ریشه WordPress دورانداختنی که `wp-settings.php` و افزونه WooCommerce را دارد.
- `OSH_TEST_WC_PLUGIN_FILE` (اختیاری): مسیر `woocommerce.php` اگر در جای پیش‌فرض نباشد.
- `OSH_TEST_DB_NAME`: نام دیتابیس با یکی از نشانگرهای `test/qa/sandbox/ci`.
- `OSH_TEST_DB_USER`، `OSH_TEST_DB_PASSWORD`، `OSH_TEST_DB_HOST`: اتصال دیتابیس؛ پیش‌فرض‌ها `root`، خالی و `127.0.0.1`.
- `WP_TESTS_DIR` (اختیاری): مسیر کتابخانه تست وردپرس؛ پیش‌فرض `vendor/wp-phpunit/wp-phpunit`.

نکته: در CI، همین تست‌ها روی دیتابیس `wordpress_test` و ریشه WordPress نصب‌شده (`wp/`) اجرا می‌شوند؛ نصب اصلی سایت تست با پیشوند `wp_` و تست‌های PHPUnit با پیشوند `wptests_` از هم جدا هستند.

### پوشش

| فایل | تمرکز P0 |
|---|---|
| `SecurityAccessTest.php` | بررسی capability و nonce، رد درخواست غیرمجاز/جعلی، بررسی static همه هندلرهای `admin_post_osh_*` برای عبور از `guard()`، AJAX وضعیت، sanitize ورودی و رد رمزهای plaintext قدیمی |
| `MessageDeletionTest.php` | حذف پیام منتشرشده تلگرام، Idempotency، محصول هرگز منتشرنشده بدون job/HTTP، endpoint بله، retry حذف ناموفق فقط با مجوز مدیر و nonce معتبر |
| `QueueProcessingTest.php` | خطای 429 و retry بدون ارسال تکراری، اقدام ناشناخته، batch با retry/dead-letter/بدون تاریخچه تکراری، تسک پایدار با cursor، بازیابی lease کهنه و عدم replay |
| `InventoryOrdersTest.php` | رزرو idempotent و آزادسازی جزئی/کامل، کاهش موجودی سفارش پرداخت‌شده یک‌بار، بازگردانی با لغو، آزادسازی hold با بازپرداخت جزئی و reconcile hold اصلی |
| `PricingValidationTest.php` | رد مقدار/دسته‌بندی نامعتبر قیمت، الزام پیش‌نمایش منطبق و اعمال batch با به‌روزرسانی قیمت/تاریخچه |
| `GroupPricingTest.php` | انتخاب چند دسته/محصول، پیش‌نمایش همه موارد، انتخاب پیش‌فرض/تک‌تک، اعمال فقط انتخاب‌شده‌ها، ردیف ردشده، پیش‌نمایش کهنه، ارسال تکراری، تغییر هم‌زمان قیمت، تنوع/ناموجود، خطای جزئی، گردکردن و حفظ قیمت حراج |
| `CampaignLifecycleTest.php` | ساخت/پیش‌نمایش/ذخیره آینده به‌صورت `SCHEDULED`، اعمال و بازگردانی قیمت واقعی ووکامرس/کانال، چرخه `ACTIVE`/`COMPLETED`/`CANCELLED`/`FAILED`، تداخل، لغو، Cron تکراری، تنوع، Jalali/DST و پیش‌نمایش کهنه |
| `AutomationNotificationsTest.php` | Soft-block با حفظ قیمت/مالکیت و عدم انتشار، آزادسازی با بازیابی موجودی، بدون تکرار، dedupe/cooldown اعلان، وضعیت صادقانه `accepted`/`transport_accepted=true`/`delivery_confirmed=false`، شمارش جداگانه خطا و retry تا terminal failed |
| `CompatibilityReliabilityTest.php` | اعلام سازگاری HPOS، ساخت سفارش Canonical با منبع در HPOS/Legacy، گزارش فروش Canonical، فیلتر منبع صفحه سفارش‌ها بدون هشدار، خطای انتقال/Timeout/قطع اتصال/پاسخ خالی یا نامعتبر HTTP 200 به‌عنوان `unknown` بدون ارسال مجدد، Envelope معتبر `ok:false` با کد 400/500/429، `Retry-After` بدنه/هدر عددی/آرایه‌ای، Redact توکن و متن خطای امن UTF-8 |
| `PerformanceTest.php` | ستون‌های واقعی ایندکس‌های `1.13.0` با `SHOW INDEX`، ترتیب قطعی/کش/سقف Query در `targetKeys()` و `applyPriceBatch()`، رفتار `truncated` در سقف دقیق و بارگذاری شرطی دارایی‌ها |
| `UiRenderingTest.php` | رندر واقعی صفحه راهنما: لینک پرش به محتوا، `main` با `tabindex`، `dir="rtl"`، دکمه تغییر تم با `aria-pressed`، حالت خالی راهنما، نبود `style`/`on*`/`<script>` inline و نقش‌های `status`/`alert` همراه `aria-live` برای پیام‌ها |

هر تست fixture خود را می‌سازد و در `finally` پاک می‌کند تا روی نصب دارای داده باقی‌مانده هم قابل اجرا باشد. وضعیت HPOS/Legacy از تنظیمات همان دیتابیس دورانداختنی خوانده می‌شود؛ تست‌های سفارش/گزارش/صفحه سفارش برای هر دو حالت نوشته شده‌اند. در آخرین اجرای محلی، PHPUnit روی ذخیره‌سازی Legacy اجرا شد و مجموعه‌های WP-CLI پایین روی HPOS فعال PASS شدند؛ برای پوشش هر دو حالت باید دیتابیس PHPUnit را نیز یک‌بار در هر حالت اجرا کرد.

## ۷. تست‌های یکپارچه قدیمی با WP-CLI

مجموعه‌های قبلی در `omniseller-hub/tests/integration/test-*.php` حفظ شده‌اند و روی یک نصب واقعی WordPress + WooCommerce با WP-CLI اجرا می‌شوند. این لایه مکمل تست‌های PHPUnit است و حذف نشده است.

### آماده‌سازی

روی نصب دورانداختنی (نام دیتابیس باید شامل `test`، `qa`، `sandbox` یا `ci` باشد):

```bash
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

```bash
wp wc hpos disable --path=/path/to/wordpress
OSH_EXPECT_LEGACY_ORDERS=1 \
OSH_TEST_WP_PATH=/path/to/wordpress \
OSH_TEST_ALLOW_WRITE=1 \
OSH_TEST_WP="$(command -v wp)" \
bash omniseller-hub/tests/run-integration.sh
```

پس از اجرا HPOS را دوباره فعال کنید (`wp wc hpos enable`). مهاجرت داده بین دو حالت **NOT TESTED** است.

### محافظ‌های ایمنی

`omniseller-hub/tests/integration/bootstrap.php` در این شرایط اجرا نمی‌شود:

- بدون WordPress (باید با `wp eval-file` اجرا شود)
- وقتی افزونه فعال نیست
- وقتی نام دیتابیس `test/qa/sandbox/ci` ندارد
- وقتی `OSH_TEST_ALLOW_WRITE=1` تنظیم نشده باشد

### مجموعه‌ها (۳۱ مجموعه)

| مجموعه | فایل | پوشش |
|---|---|---|
| فعال‌سازی | `test-activation.php` | ۱۶ جدول کلیدی (از ۲۱ جدول افزونه)، InnoDB، نسخه، کانال‌ها، HPOS |
| ارتقا | `test-upgrade.php` | checkpoint، Idempotency، جلوگیری از نزول نسخه، Upgrade از checkpoint ۱.۶.۰ |
| رزرو | `test-reservations.php` | Hold، تکرارناپذیری، آزادسازی جزئی و کامل |
| بازنشستگی موجودی و تخصیص | `test-inventory-retirement.php` | نبود کلاس/هندلر/UI تخصیص، حفظ ردیف‌های تاریخی، نبود اثر سهم تاریخی بر انتشار، رزرو فقط در `main`، رد تعدیل غیرمرکزی، آزادسازی ایمن رزروهای تاریخی |
| صف | `test-queue.php` | Batch/Job، Retry، Dead Letter، عدم ارسال تکراری |
| سفارش | `test-orders.php` | کاهش یک‌باره، لغو، بازپرداخت جزئی، HPOS فعال، هم‌ترازی |
| امنیت | `test-security.php` | Guard همه هندلرها، Nonce، نقش‌ها، اعتبارسنجی، رمز، صفحه‌بندی |
| Audit | `test-audit.php` | پاک‌سازی توکن/رمز/Bearer/پاکت رمزنگاری‌شده، رویدادهای محصول/کانال برای انتشار/همگام‌سازی/حذف/خطا، عدم ثبت تکراری Retry، تغییر وضعیت، لغو، مسیر واقعی `processJob` و نمای Audit در گزارش‌ها |
| فاز ۱ | `test-phase1.php` | زمان‌بندی کمپین، ویرایش/لغو، بازار و اولویت قیمت |
| فاز ۲ | `test-phase2.php` | سفارش دستی Canonical، منبع سفارش، وضعیت کانال، موجودی و HPOS |
| فاز ۳ | `test-phase3.php` | Operation Center، Correlation/Actor، Unknown و تطبیق دستی |
| فاز ۴ | `test-phase4.php` | Capabilityها، Sync/Edit تلگرام، Dedupe، Idempotency و Unknown |
| فاز ۵ | `test-phase5.php` | کاتالوگ، انتخاب گروهی، Variation، قیمت مستقیم کانال و اولویت کمپین |
| فاز ۶ | `test-phase6.php` | Workspace، Partial SKU، کمپین Variation و عملیات محصول |
| فاز ۷A | `test-phase7a.php` | خطای مبهم HTTP، آزمون دسترسی تلگرام با HTTP جعلی، مالکیت صریح قیمت و Backfill، پایان کمپین، اعلان واقعی ایمیل (Mock) و UI آن |
| فاز ۷B | `test-phase7b.php` | گزارش فروش Canonical، چرخه کمپین، خلاصه اعلان‌ها و صداقت UI |
| اصلاح RC | `test-remediation*.php` | قفل/ژورنال کمپین، مالکیت، Soft-block اتوماسیون، Cooldown، jdate، Telegram Redaction، صفحه‌بندی Queryها |
| بله | `test-bale.php` | ثبت کانال، رمزنگاری توکن، اثبات اتصال، انتشار/ویرایش روی Host بله، قیمت مستقل، پاک‌سازی پیکربندی کانال منسوخ و رندر صفحه |
| قالب‌ها | `test-templates.php` | چهار قالب پیشنهادی، پیش‌فرض مستقل هر کانال، رندر داده واقعی، حذف خط خالی، متغیر ناشناخته، محدودیت کپشن/متن، انتخاب قالب و متن یک محصول و بازگردانی |
| رسانه محصول | `test-media.php` | عکس SVG → پیام متنی، عکس PNG → `sendPhoto` + کپشن، ویدیو/لینک مستقیم → `sendVideo`، رد لینک صفحه/فایل جعلی، تشخیص تغییر رسانه و جلوگیری از ویرایش کپشن، خطای HTTP 200 با `ok:false`، بازگشت متن فقط در رد قطعی ۴۰۰، هندلر با Nonce/دسترسی/اعتبارسنجی/Audit و تغییر Fingerprint |
| ردیابی منبع | `test-tracking.php` | لینک دقیق محصول با UTM، پذیرش فقط تلگرام/بله، Session/Cookie، انتساب سفارش HPOS/Legacy، عدم بازنویسی منبع و گزارش تفکیک‌شده |
| تکمیل | `test-completion.php` | اعتبارسنجی دسته/ارز/کمپین، CSV، تنظیمات Uninstall، هندلرهای واقعی قواعد و قیمت |
| حذف | `test-uninstall.php` | سیاست حفظ داده و کامل بودن فهرست حذف (بدون حذف واقعی در مجموعه خودکار) |
| مقیاس فاز ۴ | `test-phase4-scale.php` | تسک ۱۰٬۰۰۰ رکوردی، Automation بیش از ۱۰٬۰۰۰ محصول، Preview و Catch-up صفحه‌بندی‌شده |
| هم‌زمانی صف | `test-queue-concurrency.php` | Claim/Retry/دوباره‌کاری هم‌زمان و جلوگیری از ارسال تکراری |
| هم‌زمانی اتوماسیون | `test-automation-concurrency.php` | قفل اجرای هم‌زمان اتوماسیون |
| حذف پیام | `test-delete-message.php` | حذف پیام تلگرام/بله، Idempotency، حذف محصول منتشرنشده بدون ارسال، retry فقط مدیر مجاز/Nonce |
| الگوهای چندوهله‌ای | `test-remediation-ownership/misc/queries` و `test-remediation.php` | مالکیت قیمت، پاک‌سازی/مرزها، Queryهای صفحه‌بندی‌شده و رگرسیون‌های RC |

ترتیب پیش‌فرض در `run-integration.sh` هر ۳۱ مجموعه را اجرا می‌کند؛ `uninstall` عمداً آخر اجرا می‌شود و در حالت پیش‌فرض هیچ جدولی را حذف نمی‌کند. در آخرین اجرای محلی این لایه **۳۱ مجموعه / ۶۱۵ بررسی / ۰ شکست** بوده است.

### نکته درباره ایمیل و HTTP در تست‌ها

- تست‌های `test-phase7a.php` مسیر `wp_mail` را با فیلتر `pre_wp_mail` و تلگرام را با `pre_http_request` Mock می‌کنند؛ `test-bale.php` و `test-media.php` همین کار را برای بله/تلگرام انجام می‌دهند. هیچ پیام/ایمیل واقعی ارسال نمی‌شود و این Mock جایگزین تست زنده نیست.
- در محیط Termux ممکن است خطای `sh: /usr/sbin/sendmail: inaccessible or not found` در مجموعه‌های قدیمی سفارش دیده شود؛ این خطای محیطی از قبل موجود است و به شکست بررسی تبدیل نمی‌شود.

## ۸. تست مرورگر

```bash
ADMIN_USER=admin ADMIN_PASS=your-password \
CHROME_BIN=chromium-browser \
node omniseller-hub/tests/browser/cdp-smoke.mjs http://127.0.0.1:8097
```

- بدون `ADMIN_PASS` اجرا نمی‌شود.
- روی یک سایت وردپرس دورانداختنی در حال اجرا با افزونه فعال اجرا شود؛ هرگز روی فروشگاه واقعی اجرا نشود.
- بررسی‌ها: ورود، منوی شش‌بخشی، حذف قیمت بازار/تبدیل ارز، صفحات کلیدی (محصولات، موجودی، همگام‌سازی، سفارش‌ها، گزارش‌ها، قالب‌ها، راهنما، کمپین سه‌مرحله‌ای، اتوماسیون، کانال‌ها)، بخش عکس و ویدیوی محصول در جزئیات محصول (بارگذاری عکس/ویدیو، لینک مستقیم، دو انتخابگر کتابخانه رسانه، حذف صریح و راهنمای تغییر رسانه پیام منتشرشده)، RTL، سرریز افقی دسکتاپ/موبایل، فونت محلی، نشت CSS، AJAX وضعیت عملیات، خطاهای PHP/JavaScript/شبکه، شفافیت آزمایش اتصال کانال و تاریخچه اعلان ایمیل.
- **بررسی‌های فاز ۹:** لینک پرش به محتوا و `<main id="osh-main-content" tabindex="-1">`، `aria-current="page"` زیرتب فعال، صفر بودن `[style]`/`[onclick]`/`[onsubmit]`/`<script>` داخل `.osh-main`، کلاس بدنه `osh-admin-page`، تغییر حالت تیره/روشن و ذخیره‌سازی `localStorage` و حفظ آن پس از بارگذاری مجدد، جست‌وجوی زنده راهنما و حالت خالی آن، و نمایش وضعیت لودینگ/نتیجه در انتخابگر محصول. نتیجه آخرین اجرای محلی: **۵۶/۵۶ PASS** (۱ گروه شرطی SKIP) بدون خطای PHP/JS/شبکه.
- اسکریپت عکس‌برداری قبل/بعد: `omniseller-hub/tests/browser/capture-ui.mjs` (خروجی در `omniseller-hub/docs/ui-screenshots/` و گزارش در `docs/UI-REVIEW.md`).
- یک گروه شرطی «ماندگاری انتخاب گروهی» ممکن است در نصب با کاتالوگ کمتر از دو صفحه SKIP شود؛ خروجی گزارش JSON این مورد را ثبت می‌کند.
- در این محیط محلی اجرای تازه مرورگر در فازهای قبلی به دلیل `ERR_CONNECTION_REFUSED` در هارنس CDP/headless انجام نشد (**NOT TESTED** در فاز ۵)؛ در فاز ۹ روی سایت دورانداختنی محلی `http://127.0.0.1:8097` اجرا و PASS شد. CI همچنان این مرحله را اجرا می‌کند.

## ۹. ساخت بسته Runtime

```bash
composer build
```

`bin/build-plugin.sh` ابتدا `test-release.php` را اجرا می‌کند تا نسخه هدر، `OSH_VERSION`، `readme.txt`، changelog و نسخه اسکیما هم‌راستا باشند و سپس با `bin/build-pot.php --check` به‌روزبودن POT را بررسی می‌کند؛ آن‌گاه فقط فایل‌های Runtime را در `build/omniseller-hub-<version>.zip` می‌سازد:

- `omniseller-hub.php`، `uninstall.php`، `readme.txt`، `LICENSE`
- `includes/`
- `assets/`
- `languages/` (شامل `omniseller-hub.pot`)

تست‌ها، مستندات (`*.md` داخل پوشه‌های Runtime هم حذف می‌شوند)، `vendor/`، `bin/`، فایل‌های توسعه و آرشیوهای قدیمی در بسته نیستند. ZIP با تاریخ ثابت و ترتیب مرتب ساخته می‌شود و اسکریپت یکتایی ترتیب، نبود فایل توسعه، سلامت آرشیو، وجود فایل‌های الزامی (از جمله `LICENSE` و `languages/omniseller-hub.pot`) و checksum را بررسی می‌کند؛ فایل `build/omniseller-hub-<version>.zip.sha256` هم نوشته می‌شود. آرشیوهای تاریخی `dist/omniseller-hub-1.10.0.zip` و `dist/omniseller-hub-1.11.0.zip` خوانده یا بازنویسی نمی‌شوند.

**گزارش نصب نسخه 1.16.1 روی Jungle QA:** پیش از تغییر از دیتابیس `osh_qa_1319` (`osh_qa_1319-pre-1.16.1.sql.gz`) و پوشه افزونه `1.16.0` (`runtime/osh-1319-backup-pre-1.16.1/plugin-1.16.0`) پشتیبان گرفته شد. سپس بسته `build/omniseller-hub-1.16.1.zip` (۳۸ فایل، 473,772 بایت، SHA-256: `f2319b830a1311520fec84f97a29be10d1c21fb15a4b929fa68c0f8e3ebbba6a`) با WP-CLI نصب/فعال شد؛ هر ۳۸ فایل نصب‌شده با ZIP هم‌هش بودند. نسخه فعال `1.16.1`، اسکیمای دیتابیس `1.14.0`، ستون `category_ids` در `wp_osh_campaigns` موجود و وضعیت‌های قدیمی به `COMPLETED`/`CANCELLED` مهاجرت کردند؛ ۱۵۰ محصول، ۸ کمپین، سفارش‌ها و جدول‌های تاریخی حفظ شدند. smoke مرورگر روی `http://127.0.0.1:8098` برابر ۶۵/۶۵ با صفر خطای کنسول/شبکه، smoke زنده قیمت واقعی WooCommerce/کانال روی QA برابر ۱۸ بررسی موفق با پاک‌سازی کامل داده آزمایشی، و تست یکپارچه ۴۸ تست/۷۶۹ assertion و legacy ۳۱ مجموعه/۶۱۵ بررسی بدون شکست بودند. ارتقای Production مالک همچنان **NOT TESTED** است.

**گزارش نصب نسخه 1.16.0 روی Jungle QA:** پس از ساخت `build/omniseller-hub-1.16.0.zip` (۳۸ فایل، 456,734 بایت، SHA-256: `58f2acb19c1b4a99bc045551d2c67df485dcc600b1acd79dbfb65083ac9347e5`)، از دیتابیس `osh_qa_1319` و پوشه افزونه `1.15.0` پشتیبان گرفته شد و بسته با WP-CLI روی `runtime/osh-1319` نصب و فعال شد. نتیجه: نسخه فعال `1.16.0`، هر ۳۸ فایل هم‌هش با ZIP، ۲۱ جدول و اسکیمای `1.13.0`، ۳ کانال و ۴ قالب، ۹ صفحه مدیریت HTTP 200 بدون خطای PHP، نبود کنترل/برچسب انبار یا تخصیص در صفحه‌های موجودی و مرکز همگام‌سازی، و browser smoke روی `http://127.0.0.1:8098` برابر ۵۹/۵۹ با صفر خطای کنسول/شبکه. ارتقای واقعی Production مالک همچنان **NOT TESTED** است.

**گزارش تاریخی فاز ۱۰ (نسخه 1.15.0):** نصب واقعی بسته `build/omniseller-hub-1.15.0.zip` از فرم «افزونه‌ها → افزودن → بارگذاری» در مدیریت وردپرس روی نصب دورانداختنی `runtime/ci-repro` با Chromium/CDP آزمایش شد: وردپرس نصب و فعال‌سازی را با موفقیت انجام داد، ۳۰ فایل نصب‌شده دقیقاً با ZIP یکسان بودند (SHA-256)، نسخه 1.15.0/DB 1.13.0 و ۲۱ جدول/۴ قالب/۳ کانال برقرار بود، و browser smoke (۵۶/۵۶) و WP-CLI (۳۰ مجموعه/۶۰۰ بررسی) روی بسته نصب‌شده PASS شدند. نصب روی Staging/Production مالک همچنان **NOT TESTED** است (جزئیات در `TEST_COVERAGE.md` و `PHASE-10-REPORT.md`).

POT با `composer pot` بازتولید و با `composer pot:check` بررسی می‌شود؛ دامنه متنی `omniseller-hub` است و همه رشته‌های فعال رابط PHP/راهنما را پوشش می‌دهد (فهرست کامل رشته‌ها در `languages/omniseller-hub.pot` و ترجمه انگلیسی در `languages/omniseller-hub-en_US.po`/`.mo`). ترجمه زبان‌های غیر از فارسی/انگلیسی وجود ندارد (جزئیات در `KNOWN_LIMITATIONS.md`).

روش و اعداد بنچمارک Before/After فاز ۸ در `docs/PERFORMANCE.md` ثبت شده است؛ بنچمارک روی Fixture محلی است و جایگزین اندازه‌گیری Production نیست.

## ۱۰. GitHub Actions

فایل `.github/workflows/tests.yml`:

- `unit` روی PHP 8.1 و 8.3: نصب Composer، `composer lint` (PHP + JS + WPCS متمرکز)، `composer analyse` (PHPStan سطح ۵)، `composer test:unit`، `composer test:legacy-unit`، `composer build` و آپلود ZIP/checksum.
- `integration` روی PHP 8.3 با MySQL 8: نصب WordPress + WooCommerce، فعال‌سازی HPOS و افزونه، اجرای تست‌های یکپارچه PHPUnit روی کتابخانه تست وردپرس، سپس ۳۱ مجموعه WP-CLI و در پایان تست مرورگر Chromium/CDP.

Secrets در مخزن قرار نمی‌گیرد؛ اتصال دیتابیس CI عمومی و موقتی است. همه این مراحل روی `push` و Pull Request به `main` اجرا می‌شوند.

فایل `.github/workflows/release.yml` (فاز ۱۰) برای Push تگ‌های `v*` یا `workflow_dispatch` با ورودی نسخه: تطابق نسخه تگ/ورودی با هدر افزونه را بررسی می‌کند، `composer check` را اجرا می‌کند، ZIP و checksum را با `sha256sum -c`/`unzip -t` و بررسی فهرست فایل‌ها (الزام LICENSE/POT و نبود مسیرهای توسعه) اعتبارسنجی می‌کند و با `gh release create` GitHub Release را همراه ZIP و `.sha256` منتشر می‌کند. این گردش‌کار در این محیط محلی اجرا نشده و **NOT TESTED** است.

## ۱۱. افزودن تست جدید

### PHPUnit
1. تست واحد را در `tests/phpunit/unit/<Name>Test.php` (بدون WordPress) یا تست یکپارچه را در `tests/phpunit/integration/<Name>Test.php` با ارث‌بری از `OshIntegrationTestCase` بسازید.
2. در تست یکپارچه fixture را خودتان بسازید و در `finally` پاک کنید؛ به داده یا تنظیمات محیطی وابسته نباشید.
3. برای هر مسیر P0 (دسترسی، پرداخت/سفارش، صف، حذف/ویرایش داده) حداقل یک تست منفی و یک تست مثبت اضافه کنید.

### WP-CLI قدیمی
1. تست PHP یکپارچه را در `omniseller-hub/tests/integration/test-<name>.php` بسازید و با `require_once __DIR__ . '/bootstrap.php';` شروع کنید.
2. از `osh_check()` و در پایان `osh_summary()` استفاده کنید.
3. در `finally` همه محصولات/سفارش‌ها/ردیف‌های آزمایشی را پاک کنید.
4. نام مجموعه را به `OSH_TEST_SUITE` پیش‌فرض در `run-integration.sh` اضافه کنید.
5. در `TEST_COVERAGE.md` ثبت کنید.

## ۱۲. رفع اشکال

- `Refusing to use database ...`: نام دیتابیس تست PHPUnit یا WP-CLI باید شامل `test/qa/sandbox/ci` باشد.
- `Run composer install ... vendor/bin/... missing`: وابستگی‌های توسعه نصب نیستند.
- `OmniSeller Hub is not active`: افزونه را در همان نصب دورانداختنی فعال کنید.
- `WordPress core was not found`: مقدار `OSH_TEST_WP_CORE_DIR` را به ریشه WordPress دورانداختنی درست تنظیم کنید.
- خطای اتصال دیتابیس: سرویس MariaDB/MySQL را اجرا و متغیرهای `OSH_TEST_DB_*` را بررسی کنید.
- PHPStan روی برخی محیط‌های سبک خطای حافظه می‌دهد: از `composer analyse` استفاده کنید یا `--memory-limit=1G` بدهید.
- Chromium پیدا نشد: `CHROME_BIN` را تنظیم کنید.
- خروجی تست مرورگر: اسکریپت `cdp-smoke.mjs` گزارش JSON را به stdout می‌نویسد و در صورت شکست با کد غیرصفر خارج می‌شود.
