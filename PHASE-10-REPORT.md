# گزارش فاز ۱۰ — بسته‌بندی آماده فروش

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.15.0` / `1.13.0` (فقط بسته‌بندی/مستندات/i18n؛ اسکیمای دیتابیس و منطق محصول بدون تغییر)
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون Push، Deploy، Tag، Release، ارسال واقعی به کانال/ایمیل، تغییر تنظیمات سرور/دیتابیس Production یا دست‌زدن به `dist/`، `omniseller-hub/docs/SECURITY_AUDIT.md` و گزارش‌های تاریخی `docs/PHASE-*-REPORT.md`.
- **کامیت‌های این فاز:** `docs(license)` مجوز GPLv2، `feat(i18n)` بارگذاری Text Domain/POT/نسخه `1.15.0`، `build(release)` ساخت بسته و گردش‌کار انتشار، `docs(release)` README/CHANGELOG/راهنماها، `test(release)` تست‌ها/پوشش/گزارش؛ هر تغییر در کامیت مستقل با Conventional Commits.

## ۱. اهداف فاز و وضعیت

| هدف فاز ۱۰ | اقدام انجام‌شده | نتیجه |
|---|---|---|
| README حرفه‌ای | بازنویسی کامل `README.md` با معرفی، امکانات، پیش‌نیازها، نصب، پیکربندی، مدیریت روزمره، عیب‌یابی، سوالات متداول، توسعه/تست، مستندات و مجوز | PASS |
| CHANGELOG | ایجاد `CHANGELOG.md` به سبک Keep a Changelog با خلاصه `1.10.0` تا `1.15.0` و تکمیل Changelog/Upgrade Notice در `omniseller-hub/readme.txt` | PASS |
| مجوز | افزودن متن کامل GPLv2 در `LICENSE` و `omniseller-hub/LICENSE` (یکسان)، هم‌راستا با `License: GPLv2 or later` و `GPL-2.0-or-later` در Composer | PASS |
| مستندات کاربر و توسعه‌دهنده | ایجاد `omniseller-hub/docs/USER-GUIDE.md` (راه‌اندازی، کانال‌ها، قالب/رسانه، قیمت/موجودی/کمپین، انتشار و ناموجود، ردیابی، گزارش/CSV، اتوماسیون/ایمیل، حذف ایمن، عیب‌یابی، FAQ) و `omniseller-hub/docs/DEVELOPER.md` (ساختار، دستورات، معماری/قراردادها، هوک‌ها، دیتابیس/ارتقا، تست، i18n/POT، ساخت بسته، انتشار، چک‌لیست پیش از انتشار) | PASS |
| i18n و POT | افزودن `load_plugin_textdomain('omniseller-hub', ...)`، پوشش gettext برای رشته‌های منو/پوسته مدیریت/لینک پرش/تم/جمع‌کردن/بخش‌های راهنمای داخلی، تولید `languages/omniseller-hub.pot` با ۵۲ رشته و اسکریپت قطعی `bin/build-pot.php` (`composer pot` / `composer pot:check`) | PASS در محدوده انجام‌شده؛ پوشش کامل همه رشته‌های تاریخی و `.po/.mo` انجام نشده و در محدودیت‌ها ثبت شد |
| ساخت بسته نهایی + گردش‌کار انتشار | قطعی‌سازی `bin/build-plugin.sh` (بررسی POT، الزام `LICENSE` و POT در ZIP، حذف `*.md`/فایل‌های توسعه، بررسی صریح فهرست/یکپارچگی/checksum) و ایجاد `.github/workflows/release.yml` برای تگ `v*` یا `workflow_dispatch` با اعتبارسنجی نسخه، اجرای `composer check`، بررسی ZIP/checksum/memberها و `gh release create` | PASS برای اسکریپت و ساختار workflow؛ اجرای واقعی GitHub Actions/Release **NOT TESTED** |
| حذف فایل‌های تست/توسعه/مرده از بسته | بسته Runtime فقط ۳۰ فایل دارد؛ `tests/`، `docs/`، `vendor/`، `dist/`، `build/`، `node_modules/`، `*.md` (از جمله `assets/fonts/README.md`)، `*.zip`، `*.sha256`، `*.lock`، `*.neon`، `*.dist` حذف/رد می‌شوند؛ فونت‌های Vazirmatn و `OFL.txt` حفظ شدند | PASS |
| بررسی نهایی بسته | بررسی موفقیت `testzip()`، ترتیب/نام قطعی entryها، SHA-256، حضور `LICENSE` و `languages/omniseller-hub.pot` و نبود مسیرهای توسعه | PASS |
| چک‌لیست Definition of Done و گزارش | تکمیل چک‌لیست بخش ۶ و به‌روزرسانی `TEST_COVERAGE.md` / `TESTING.md` / `KNOWN_LIMITATIONS.md` / `ARCHITECTURE.md` / `SECURITY.md` | PASS |

## ۲. تغییرات اصلی

### الف) مستندات، مجوز و نسخه

- `README.md` از توضیحات کوتاه به راهنمای کامل محصول تبدیل شد و هیچ قیمت، ادعای فروش یا عدد بازار ساختگی ندارد؛ محدودیت‌های تست‌نشده صریح ذکر شده‌اند.
- `CHANGELOG.md` و `omniseller-hub/readme.txt` هر دو نسخه `1.15.0` را به‌عنوان آخرین نسخه دارند و هدر افزونه/`OSH_VERSION` نیز `1.15.0` است؛ اسکیمای `OSH_Upgrades::VERSION` روی `1.13.0` ثابت ماند تا تست‌های فازهای ۸/۹ معتبر بمانند.
- `LICENSE` و `omniseller-hub/LICENSE` دقیقاً یکسان‌اند و `omniseller-hub/LICENSE` در بسته Runtime قرار می‌گیرد.
- `omniseller-hub/docs/USER-GUIDE.md` و `omniseller-hub/docs/DEVELOPER.md` اضافه شدند؛ مستندات `ARCHITECTURE.md`، `KNOWN_LIMITATIONS.md`، `TESTING.md`، `TEST_COVERAGE.md` و `SECURITY.md` به‌روزرسانی شدند.

### ب) i18n و POT

- `OSH_Admin::init()` در ابتدای ثبت هوک‌ها `load_plugin_textdomain('omniseller-hub', false, dirname(plugin_basename(OSH_FILE)) . '/languages')` را فراخوانی می‌کند.
- ۵۲ رشته منو/پوسته/لینک پرش/تم/جمع‌کردن/راهنمای داخلی با توابع gettext و دامنه `omniseller-hub` علامت‌گذاری شدند؛ متن‌های تاریخی که تست‌ها/رشته‌های ثابت به آن‌ها وابسته‌اند دست‌نخورده ماندند.
- `bin/build-pot.php` بدون وابستگی خارجی، POT قطعی با مراجع فایل/خط و هدر `Project-Id-Version`/`X-Domain` تولید می‌کند و با `--check` به‌روزبودن را بررسی می‌کند. `composer pot` و `composer pot:check` اضافه و `pot:check` وارد `composer check` و اسکریپت ساخت شد.

### ج) ساخت بسته و گردش‌کار انتشار

- `bin/build-plugin.sh` پیش از ساخت `test-release.php` و `build-pot.php --check` را اجرا می‌کند؛ ساخت ZIP با زمان/مجوز ثابت و ترتیب مرتب انجام می‌شود؛ فایل‌های `.md` از پوشه‌های Runtime حذف می‌شوند؛ حضور `LICENSE` و `languages/omniseller-hub.pot` الزامی است؛ فایل‌های توسعه/آرتیفکت‌های ساخت رد می‌شوند؛ خروجی `.sha256` نوشته و بررسی می‌شود.
- `.github/workflows/release.yml` روی تگ `v*` یا `workflow_dispatch` (با ورودی نسخه) اجرا می‌شود، نسخه ورودی/تگ را با هدر افزونه تطبیق می‌دهد، `composer check` را اجرا می‌کند، ZIP/checksum اعتبارسنجی می‌کند و با `gh release create` بسته و checksum را منتشر می‌کند. این فایل فقط نوشته و به‌صورت ایستا تست شده است؛ هیچ Tag/Push/Release انجام نشد.

### د) حفظ نامتغیرهای محصول

- هیچ تغییر رفتاری در قیمت‌گذاری، موجودی، کمپین، صف، کانال‌ها، گزارش‌ها یا UI داده نشد؛ متن‌های asserted قبلی (`osh-notice error`، `osh-notice success`، «محصول پیدا نشد»، «عملیات اخیر»، «اتصال تلگرام»، «اتصال بله»، «کاتالوگ محصولات»، برچسب‌ها و نام قالب‌ها) حفظ شدند.
- قواعد محصول دست‌نخورده در کد و مستندات بازتاب یافته‌اند: کانال‌ها فقط ترافیک را به ووکامرس هدایت می‌کنند، کلیک با سفارش اشتباه نمی‌شود، سفارش بدون منبع «نامشخص» می‌ماند، ویرایش خودکار فقط روی پیام‌های منتشرشده انجام می‌شود، محصول منتشرنشده خودکار منتشر نمی‌شود، پیش‌فرض ناموجود ویرایش پیام به «ناموجود» است و برداشتن پیام فقط با انتخاب صریح مدیر انجام می‌شود.

## ۳. شواهد تست نهایی (اجرای محلی)

| بررسی | نتیجه واقعی |
|---|---|
| `bash bin/lint.sh` (syntax PHP/JS + PHPCS متمرکز) | **PASS — ۲۰/۲۰** |
| PHPStan سطح ۵ با `phpVersion: 80000` | **PASS — ۰ خطا** (هشدار محیطی بارگذاری turbo extension در Termux) |
| Parser نحو PHP 8.0 روی فایل‌های PHP افزونه/تست | **PASS — ۸۱ فایل، ۰ خطا** |
| `php bin/build-pot.php --check` | **PASS — ۵۲ رشته، POT به‌روز** |
| PHPUnit unit | **PASS — ۴۲ تست، ۵۲۳ assertion** |
| PHPUnit integration (PHP 8.5.13 / WP 7.2 / WC 11.3.2 / `osh_phpunit_test`) | **PASS — ۳۱ تست، ۴۰۳ assertion** |
| تست‌های واحد قدیمی | **PASS — ۵ فایل، ۹۵ بررسی، ۰ شکست** |
| مجموعه‌های یکپارچه WP-CLI (HPOS فعال) | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| Browser Chromium/CDP روی سایت محلی | **PASS — ۵۶/۵۶ بررسی** (۱ گروه شرطی SKIP: کاتالوگ کمتر از دو صفحه)، بدون خطای PHP/JS/شبکه |
| `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.15.0.zip`، ۳۰ فایل Runtime، ۳۴۷٬۰۴۱ بایت، SHA-256: `a92f3d30bd111d887b166bbc2954652e1d248b256876f411bab41d30da2edfe9`** |
| `.github/workflows/release.yml` | **NOT TESTED — Tag/Push/Release انجام نشد؛ ساختار با `PackagingAndReleaseTest` بررسی شد** |
| نصب واقعی ZIP از فرم مدیریت وردپرس (پیگیری پس از گزارش) | بارگذاری `build/omniseller-hub-1.15.0.zip` با Chromium/CDP در «افزونه‌ها → افزودن → بارگذاری» روی `runtime/ci-repro` | **PASS — نصب و فعال‌سازی موفق، ۳۰ فایل نصب‌شده دقیقاً برابر ZIP، نسخه 1.15.0/DB 1.13.0، ۲۱ جدول، ۴ قالب، ۳ کانال، بدون خطای کنسول/شبکه؛ مرورگر ۵۶/۵۶ و WP-CLI ۳۰/۶۰۰/۰ روی بسته نصب‌شده PASS** (جزئیات در بخش ۶) |

یادداشت شفافیت: در نخستین اجرای مجدد مجموعه‌های WP-CLI روی دیتابیس دورانداختنی `osh_ci_repro`، ۹۴ سفارش Fixture متعلق به اجرای نیمه‌تمام قبلی `phase7b` (تاریخ `2026-04-10`) باقی مانده بود و تست صفحه‌بندی گزارش را موقتاً ناموفق کرد؛ آن ۹۴ ردیف فقط از همان دیتابیس دورانداختنی پاک شد و پس از آن هر ۳۰ مجموعه با ۶۰۰ بررسی و ۰ شکست PASS شد. هیچ داده Production حذف یا تغییر داده نشد.

### محتوای بسته بررسی‌شده

- ۳۰ فایل Runtime: `omniseller-hub.php`، `uninstall.php`، `readme.txt`، `LICENSE`، `includes/*.php` (۱۹ فایل)، `assets/admin.css`، `assets/admin.js`، `assets/front.css`، `assets/fonts/OFL.txt` و سه فونت `Vazirmatn-{Regular,SemiBold,Bold}.woff2`، و `languages/omniseller-hub.pot`.
- خارج از بسته: تست‌ها، مستندات `.md` (از جمله `assets/fonts/README.md`)، `docs/`، `vendor/`، `dist/`، `build/`، `node_modules/`، فایل‌های ZIP/SHA/قفل/تنظیمات ابزار توسعه.

## ۴. موارد BLOCKED / NOT TESTED (صادقانه)

- **گردش‌کار انتشار و CI:** تگ‌گذاری، Push، اجرای واقعی `.github/workflows/release.yml`، `gh release create` و CI روی Push انجام نشد و **NOT TESTED/BLOCKED** است (سیاست عدم Push/Release/Deploy).
- **نصب واقعی ZIP از فرم مدیریت وردپرس (به‌روزرسانی ۱۸ دسامبر ۲۰۲۶ — PASS):** در گزارش اولیه این مورد NOT TESTED ثبت شده بود؛ سپس در پیگیری فاز ۱۰ بسته واقعی از فرم «افزونه‌ها → افزودن → بارگذاری» در Chromium/CDP روی نصب دورانداختنی `runtime/ci-repro` نصب، فعال و تست شد و PASS شد (جزئیات کامل در بخش ۶). نصب روی Staging/Production مالک همچنان **NOT TESTED** است.
- **i18n کامل:** فقط ۵۲ رشته منو/پوسته/راهنمای داخلی در POT استخراج شده‌اند؛ بسیاری از رشته‌های تاریخی داخل صفحات و پیام‌ها همچنان فارسی ثابت و خارج از gettext هستند. فایل‌های ترجمه `.po`/`.mo` و ترجمه واقعی در وردپرس با زبان دیگر **NOT TESTED** است. این محدودیت در README، DEVELOPER و KNOWN_LIMITATIONS ثبت شده است.
- **حداقل نسخه‌های اعلامی:** اجرای واقعی روی PHP 8.0، WordPress 6.0 و WooCommerce 8.0 و ماتریس کامل نسخه‌ها **NOT TESTED** است؛ فقط Parser/PHPStan با هدف PHP 8.0 و اجرای محلی PHP 8.5.13/WP 7.2/WC 11.3.2 انجام شد.
- **سرویس‌های زنده و زیرساخت:** ارسال واقعی تلگرام/بله و Rate Limit، آپلود واقعی رسانه به APIها، SMTP/تحویل ایمیل واقعی، Checkout/پرداخت واقعی، Cron/Action Scheduler روی هاست واقعی، مجوز فایل‌ها/TLS/WAF/پیکربندی سرور/سخت‌سازی دیتابیس، Uninstall روی Production، مهاجرت HPOS↔Legacy، افزونه‌های شخص ثالث و تست نفوذ مستقل **BLOCKED/NOT TESTED** هستند.
- **دسترس‌پذیری و مرورگرها:** بازبینی کامل WCAG AA با ابزار خودکار/صفحه‌خوان واقعی، پیمایش کامل کیبورد، بزرگ‌نمایی ۲۰۰٪ و مرورگرهای غیر Chromium **NOT TESTED** است.
- **بازبینی مستقل و انتشار عمومی:** بازبینی WordPress.org/فروش تجاری، تأیید حقوقی مستقل متن مجوز و تست مستقل امنیت انجام نشده است.

## ۵. معیارهای پذیرش فاز ۱۰ (Definition of Done)

- [x] README حرفه‌ای با معرفی، امکانات، پیش‌نیازها، نصب، پیکربندی، عیب‌یابی و سوالات متداول نوشته شد؛ لینک‌های مستندات/مجوز معتبرند و هیچ قیمت یا ادعای ساختگی ندارد (تست واحد PASS).
- [x] `CHANGELOG.md` ایجاد و نسخه/ChangeLog/Upgrade Notice در `readme.txt` با هدر افزونه و `OSH_VERSION` روی `1.15.0` هم‌راستا شد؛ `test-release.php` و `PackagingAndReleaseTest` PASS.
- [x] مجوز GPLv2 کامل در ریشه و افزونه یکسان است، در `readme.txt`/`composer.json` اعلام شده و در ZIP قرار می‌گیرد.
- [x] راهنمای کاربر تمام موضوعات الزامی (نصب، کانال‌ها، قالب/رسانه، قیمت/موجودی/کمپین، انتشار/ناموجود، ردیابی، گزارش/CSV، اتوماسیون/ایمیل، حذف ایمن، عیب‌یابی، FAQ) را پوشش می‌دهد.
- [x] راهنمای توسعه‌دهنده ساختار، دستورات، معماری/قراردادها، هوک‌ها، دیتابیس/ارتقا، تست‌ها، i18n/POT، ساخت Runtime، نسخه‌گذاری/انتشار و چک‌لیست پیش از انتشار را پوشش می‌دهد.
- [x] Text Domain بارگذاری شد، POT قطعی با ۵۲ رشته ساخته شد و `build-pot.php --check` در تست و ساخت بسته اجباری است (با ثبت صریح محدودیت: پوشش کامل رشته‌های تاریخی و `.po/.mo` انجام نشده).
- [x] اسکریپت ساخت بسته Runtime قطعی با checksum می‌سازد، وجود `LICENSE`/POT/فایل‌های الزامی را بررسی می‌کند و فایل‌های تست/توسعه/مستندات/آرتیفکت‌ها را حذف یا رد می‌کند.
- [x] گردش‌کار انتشار GitHub Actions با اعتبارسنجی نسخه، اجرای `composer check`، بررسی ZIP/checksum/memberها و انتشار دارایی‌ها نوشته و ایستا تست شد (اجرای واقعی آن به‌دلیل عدم Push/Tag/Release صادقانه NOT TESTED است).
- [x] بسته نهایی بررسی شد: ZIP سالم، ۳۰ فایل Runtime، ۳۴۷٬۰۴۱ بایت، SHA-256 ثبت‌شده، شامل `LICENSE` و POT و فونت‌ها/OFL، بدون فایل تست/توسعه/مرده.
- [x] نسخه افزونه در هدر/`OSH_VERSION`/`readme.txt`/`CHANGELOG.md` به `1.15.0` رسید و اسکیمای `1.13.0` بدون تغییر ماند تا تست‌های فاز ۸/۹ معتبر بمانند.
- [x] نامتغیرهای محصول و assertهای قبلی حفظ شدند؛ همه تست‌های واحد/یکپارچه/WP-CLI/مرورگر سبز هستند (۴۲ تست unit، ۳۱ تست integration، ۳۰ مجموعه WP-CLI، ۵۶/۵۶ مرورگر، ۹۵ بررسی legacy unit).
- [x] هیچ Secret/توکن/گذرواژه‌ای در تغییرات ثبت نشد؛ `dist/`، گزارش‌های تاریخی `docs/PHASE-*-REPORT.md`، `SECURITY_AUDIT.md` و فایل‌های بیرونی مخزن دست‌نخورده ماندند.
- [x] گزارش فاز و `TEST_COVERAGE.md` / `TESTING.md` / `KNOWN_LIMITATIONS.md` / `SECURITY.md` / `ARCHITECTURE.md` به‌روزرسانی شدند و موارد BLOCKED/NOT TESTED صادقانه ثبت شدند.
- [x] نصب واقعی بسته از فرم «افزونه‌ها → افزودن → بارگذاری» روی نصب دورانداختنی با مرورگر واقعی انجام و PASS شد (پیگیری فاز ۱۰؛ بخش ۶).
- [ ] اعتبارسنجی بیرونی/Production (اجرای واقعی Release workflow، سرویس‌های زنده، حداقل نسخه‌ها، بازبینی مستقل امنیت/دسترس‌پذیری و نصب روی Staging/Production مالک) خارج از محدوده مجاز این محیط است و نیازمند مجوز و محیط واقعی مالک است.

## ۶. پیوست — تست نصب واقعی ZIP از مدیریت وردپرس (۱۸ دسامبر ۲۰۲۶)

پس از گزارش اولیه فاز ۱۰، بسته `build/omniseller-hub-1.15.0.zip` روی نصب دورانداختنی `runtime/ci-repro` از مسیر واقعی مدیریت وردپرس نصب شد:

1. افزونه موجود روی همان نصب دورانداختنی غیرفعال و پوشه آن موقتاً کنار گذاشته شد (دیتابیس و داده‌ها حفظ شد).
2. مرورگر Chromium از طریق CDP وارد پنل مدیریت شد و صفحه «افزونه‌ها → افزودن → بارگذاری» (`plugin-install.php?tab=upload`) را باز کرد؛ فایل ZIP در ورودی `#pluginzip` انتخاب و فرم ارسال شد.
3. وردپرس پیام «Plugin installed successfully.» را نمایش داد؛ لینک «Activate Plugin» کلیک شد و پیام «Plugin activated.» نمایش داده شد.
4. مقایسه فایل‌ها: ۳۰ فایل نصب‌شده دقیقاً برابر ۳۰ فایل ZIP و همه SHA-256ها یکسان بودند؛ هیچ فایل اضافه یا کم نبود.
5. وضعیت پس از نصب: افزونه فعال با `OSH_VERSION=1.15.0`، `osh_db_version=1.13.0`، بدون `osh_upgrade_failure`، ۲۱ جدول `wp_osh_*`، ۴ قالب سیستمی، کانال‌های `bale,telegram,woocommerce` و داده‌های Audit قبلی دست‌نخورده (۶٬۴۲۸ ردیف).
6. صفحه «محصولات و قیمت» بدون خطای PHP رندر شد؛ تست مرورگر `cdp-smoke.mjs` روی همین نصب **۵۶/۵۶ PASS** (۱ Skip شرطی، ۰ خطای کنسول/شبکه) شد.
7. مجموعه‌های WP-CLI روی همین بسته نصب‌شده مجدداً اجرا شد: **۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست**.
8. مرورگر/اسکریپت تست فقط روی نصب دورانداختنی اجرا شد و هیچ تماس بیرونی/Send واقعی/تغییر Production انجام نشد.
9. نصب نهایی روی کلون QA «فروشگاه جنگل» (`runtime/osh-1319/wp`، DB `osh_qa_1319`، `http://127.0.0.1:8098`) پس از پشتیبان‌گیری DB (dump gzip) و پوشه افزونه قبلی انجام شد: `1.11.1`/DB `1.11.0` → `1.15.0`/DB `1.13.0`، بدون `upgrade_failure`، ۲۱ جدول، ۴ قالب، کانال‌های `bale,telegram,woocommerce`، ۱۲۰ محصول منتشرشده و ۱۷۹ ردیف Audit حفظ شد؛ ۳۰ فایل نصب‌شده با ZIP یکسان (SHA-256) و تست مرورگر ۵۹/۵۹ PASS شد. فروشگاه واقعی `wordpress/` (DB `woo100`) دست‌نخورده ماند.
