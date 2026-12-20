# راهنمای توسعه‌دهنده و انتشار OmniSeller Hub

این سند برای توسعه‌دهندگان، نگهدارندگان و مسئولان انتشار افزونه OmniSeller Hub (نسخه `1.16.0`، اسکیمای دیتابیس `1.13.0`) نوشته شده است.

## ۱. پیش‌نیازهای توسعه

- PHP `8.1+` برای اجرای ابزارهای توسعه (کد Runtime باید سازگار با PHP `8.0+` بماند؛ PHPStan و Parser روی `8.0` تنظیم شده‌اند).
- Composer 2
- Node.js 18+ (بررسی نحو JS و تست مرورگر)
- Python 3 (ساخت ZIP قطعی)
- MariaDB/MySQL و یک نصب دورانداختنی WordPress/WooCommerce برای تست‌های یکپارچه

```bash
composer install
```

## ۲. ساختار مخزن

```text
omniseller-hub/                 # ریشه افزونه (Runtime)
  omniseller-hub.php            # هماهنگ‌کننده/بوت‌استرپ، ثابت‌ها، هوک‌ها، اسکیما، helperهای مشترک و wrapperهای عمومی
  uninstall.php                 # حذف ایمن/کامل داده‌ها
  readme.txt                    # توضیحات و changelog وردپرس
  LICENSE                       # GPL-2.0-or-later (همراه بسته Runtime)
  includes/                     # کلاس‌های دامنه، اتصال‌ها و ماژول‌های مستقل ادمین/صف
    class-osh-admin-ui.php      # پوسته، منو، داشبورد، تنظیمات عمومی و راهنما
    class-osh-admin-products.php # قیمت، رسانه، موجودی، انتخابگر و قواعد قیمت کانال
    class-osh-admin-campaigns.php # کمپین‌ها، زمان‌بندی و نمایش فروشگاهی
    class-osh-admin-reports.php # گزارش‌ها، تاریخچه قیمت، CSV و Audit Log
    class-osh-admin-channels.php # اتصال کانال‌ها، قالب‌ها و پیش‌نمایش/انتشار
    class-osh-admin-operations.php # سفارش‌ها، اتوماسیون و بررسی/تعمیر
    class-osh-queue.php         # صف پایدار، Retry/تطبیق/بازیابی و Taskهای مرحله‌ای
  assets/                       # CSS/JS/فونت‌های محلی (OFL)
  languages/omniseller-hub.pot  # الگوی ترجمه gettext (1175 رشته یکتا)
  languages/omniseller-hub-en_US.po/.mo # ترجمه کامل انگلیسی
  docs/                         # مستندات کاربر/توسعه‌دهنده (خارج از بسته)
  tests/                        # تست‌های legacy و مرورگر (خارج از بسته)
tests/phpunit/                  # تست‌های PHPUnit واحد و یکپارچه (خارج از بسته)
bin/                            # اسکریپت‌های lint، تست legacy، POT و ساخت بسته
.github/workflows/tests.yml     # CI تست‌ها
.github/workflows/release.yml   # CI انتشار GitHub Release (فقط با تگ/dispatch)
docs/                           # مستندات تاریخی/تصمیمات پروژه (خارج از بسته)
```

فقط `omniseller-hub.php`، `uninstall.php`، `readme.txt`، `LICENSE`، `includes/`، `assets/` و `languages/` وارد ZIP می‌شوند. فایل‌های `*.md` داخل `assets/`/`includes/`/`languages/` و همچنین `tests/`، `docs/`، `vendor/`، `bin/` و `dist/` هرگز وارد بسته نمی‌شوند.

## ۳. دستورات رایج

```bash
composer lint          # php -l روی omniseller-hub/tests + node --check + PHPCS متمرکز
composer pot           # تولید languages/omniseller-hub.pot
composer pot:check     # بررسی به‌روزبودن POT
composer analyse       # PHPStan سطح ۵ با هدف PHP 8.0
composer test:unit     # PHPUnit واحد (بدون WordPress)
composer test:legacy-unit
composer test:integration  # نیازمند نصب دورانداختنی WordPress/WooCommerce
composer build         # test-release + pot:check + ساخت ZIP قطعی
composer check         # lint + pot:check + analyse + unit + legacy-unit + build
```

### بررسی نحو PHP 8.0

```bash
files=$(find omniseller-hub tests/phpunit tests -name '*.php' -not -path '*/vendor/*' | sort -u)
vendor/bin/php-parse --version=8.0 $files
```

## ۴. معماری و قراردادها

- **یکپارچگی با WooCommerce:** محصول/قیمت/موجودی/سفارش از APIهای Canonical ووکامرس استفاده می‌کنند. سازگاری HPOS روی `before_woocommerce_init` اعلام می‌شود.
- **ورودی/خروجی امن:** همه ورودی‌ها از helperهای اسکالر خوانده و همه خروجی‌ها با `esc_html`/`esc_attr`/`esc_url`/`esc_textarea`/`wp_kses_post` چاپ می‌شوند.
- **دسترسی:** هر هندلر `admin_post_osh_*` باید از `guard()` (capability `manage_woocommerce` + nonce) عبور کند؛ دو اکشن AJAX فقط برای مدیر و با nonce هستند. یک تست static این قرارداد را بررسی می‌کند.
- **صف:** کارهای ارسال در جدول `osh_jobs` با claim اتمی نگه داشته می‌شوند. خطای مبهم (`unknown`) هرگز خودکار Retry نمی‌شود. موفقیت فقط با پاسخ معتبر API ثبت می‌شود.
- **قیمت کانال:** اولویت قانون محصول > دسته‌بندی > عمومی و سپس اولویت عددی/جدیدترین شناسه. قیمت کانال هرگز از قیمت ناموجود WooCommerce ساخته نمی‌شود.
- **موجودی:** WooCommerce تنها منبع موجودی `main` است؛ رزروها و دفتر گردش در جدول‌های اختصاصی نگهداری می‌شوند. چند انبار و تخصیص سهم کانال از نسخه ۱٫۱۶٫۰ بازنشسته شده‌اند؛ جدول `channel_allocations` و ردیف‌های تاریخی برای ایمنی ارتقا حفظ می‌شوند اما در کد فعال خوانده نمی‌شوند.
- **قالب‌ها:** متن ساده با allowlist متغیر؛ متغیر ناشناخته خطاست؛ محدودیت واقعی ۱۰۲۴ (کپشن) و ۴۰۹۶ (متن) اعمال می‌شود.
- **ردیابی:** لینک محصول با UTM و `osh_channel`؛ فقط `telegram`/`bale`؛ کوکی first-party و ثبت روی سفارش؛ بدون شمارش کلیک.
- **رابط کاربری:** بدون `style=`/`onclick=`/`onsubmit=`/`<script>` در `omniseller-hub.php`؛ توکن‌های طراحی، حالت تیره، لینک پرش، `<main>`، `aria-live` و حالت‌های خالی/لودینگ/خطا/موفقیت در `assets/admin.css` و `assets/admin.js`.
- **i18n:** همه رشته‌های ثابت فارسی رابط (PHP، JavaScript و HTML) با `__()`/`esc_html__()`/`esc_attr__()`/`wp_kses_post(__())` و دامنه `omniseller-hub` پوشش داده شده‌اند (`1175` رشته یکتا در `languages/omniseller-hub.pot`). زبان رابط افزونه با گزینه `osh_locale` (پیش‌فرض `fa_IR`، گزینه دیگر `en_US`) و فیلتر `osh_plugin_locale` مستقل از زبان سایت انتخاب می‌شود؛ `loadTranslations()` برای فارسی از رشته‌های منبع و برای انگلیسی از `languages/omniseller-hub-en_US.mo` استفاده می‌کند و `isPluginRtl()` جهت `rtl`/`ltr` و `lang` را تعیین می‌کند. رشته‌های JavaScript از طریق `OSH_L10N` (ساخته‌شده با توابع gettext در PHP) ترجمه می‌شوند. هر رشته جدید قابل‌ترجمه باید با توابع gettext و دامنه افزونه نوشته شود تا `bin/build-pot.php` آن را استخراج کند.

- **Audit:** `OSH_Plugin::audit()` جزئیات حساس را حذف/ماسک می‌کند و رویدادهای نتیجه نهایی صف (`channel_published`/`channel_publish_failed`/`channel_synced`/`channel_sync_failed`/`channel_message_deleted`/`channel_message_delete_failed`)، تغییر واقعی وضعیت (`channel_state_changed`)، لغو (`job_cancelled`)، بازیابی (`jobs_marked_unknown`) و صف حذف (`channel_unpublish_queued`) با محصول/کانال ثبت می‌شوند. صفحه گزارش‌ها ۵۰ رویداد اخیر را نمایش می‌دهد. تست‌ها: `test-audit.php` و `AuditMetadataTest.php`.

جزئیات بیشتر در [`ARCHITECTURE.md`](ARCHITECTURE.md).

## ۵. هوک‌ها و فیلترهای توسعه‌پذیری

- فیلترها: `osh_dashboard_count_max_pages`، `osh_admin_picker_limit`، `osh_admin_picker_search_limit`، `osh_job_lock_timeout`، `osh_job_max_attempts`، `osh_job_backoff`، `osh_campaign_max_target_pages`، `osh_reconcile_page_size` و فیلترهای `admin_body_class`/`parent_file`/`submenu_file`.
- اتصال‌ها: `OSH_Connector_Registry::register()` برای ثبت کانال اضافی از سمت PHP.

## ۶. پایگاه داده و ارتقا

- جدول‌ها با پیشوند `{$wpdb->prefix}osh_` در `omniseller-hub.php` تعریف می‌شوند.
- `OSH_Upgrades::ensure()` با قفل اتصال، بررسی `osh_db_version` و گام‌های نسخه‌دار Migration را به‌صورت Idempotent اجرا می‌کند. هر تغییر اسکیما باید یک گام جدید با نسخه بالاتر باشد و قبل از ثبت checkpoint با یک `dbDelta` خشک همگرا شود.
- نسخه فعلی اسکیما `1.13.0` است (ایندکس‌های ترکیبی عملکردی). تغییر اسکیما در `VERSION` و کلاس `OSH_Upgrades` و تست‌های مربوطه ثبت می‌شود.
- نزول به نسخه قدیمی‌تر رد می‌شود.

## ۷. تست‌ها

```bash
# واحد (بدون WordPress)
php -d memory_limit=512M vendor/bin/phpunit --configuration phpunit.xml.dist

# یکپارچه روی نصب دورانداختنی (هرگز روی فروشگاه واقعی)
OSH_TEST_WP_CORE_DIR=/path/to/wp \
OSH_TEST_DB_NAME=osh_phpunit_test \
OSH_TEST_DB_USER=root \
OSH_TEST_DB_PASSWORD= \
OSH_TEST_DB_HOST=127.0.0.1 \
php -d memory_limit=512M vendor/bin/phpunit --configuration phpunit-integration.xml.dist

# Legacy unit
bash bin/run-legacy-unit-tests.sh

# Legacy WP-CLI integration روی نصب دورانداختنی
OSH_TEST_WP_PATH=/path/to/wp OSH_TEST_ALLOW_WRITE=1 bash omniseller-hub/tests/run-integration.sh

# تست مرورگر Chromium/CDP
ADMIN_USER=admin ADMIN_PASS=your-password \
node omniseller-hub/tests/browser/cdp-smoke.mjs http://127.0.0.1:8099
```

نام دیتابیس تست باید شامل `test`/`qa`/`sandbox`/`ci` باشد. تست‌های یکپارچه فقط روی دیتابیس و نصب دورانداختنی اجرا می‌شوند و تست‌های مخرب (حذف/Uninstall) محافظ صریح دارند.

تست‌های Phase 10 در `tests/phpunit/unit/PackagingAndReleaseTest.php` هم‌راستایی نسخه، وجود `LICENSE`/`CHANGELOG.md`/`README.md`، بخش‌های مستندات، POT و i18n، اسکریپت ساخت و گردش‌کار Release را بررسی می‌کنند.

## ۸. i18n و فایل POT

```bash
composer pot         # بازتولید omniseller-hub/languages/omniseller-hub.pot
composer pot:check   # در CI/build باید up-to-date باشد
```

- دامنه متنی: `omniseller-hub` (`Text Domain` و `Domain Path: /languages` در هدر افزونه).
- `bin/build-pot.php` با `token_get_all` فقط فراخوانی‌های `__`, `_e`, `esc_html__`, `esc_attr__`, `esc_html_e`, `esc_attr_e` با دامنه `omniseller-hub` در `omniseller-hub.php`، `uninstall.php` و `includes/*.php` را استخراج می‌کند. ارجاع‌ها و ترتیب خروجی قطعی است.
- پس از افزودن/تغییر رشته قابل‌ترجمه، `composer pot` را اجرا کنید و POT، `languages/omniseller-hub-en_US.po` و `.mo` را در همان Commit به‌روز کنید.
- ترجمه انگلیسی کامل در `languages/omniseller-hub-en_US.po` و `.mo` قرار دارد؛ زبان پیش‌فرض افزونه فارسی (`fa_IR`) است و زبان انگلیسی از «تنظیمات → عمومی» یا فیلتر `osh_plugin_locale` انتخاب می‌شود. تست `tests/phpunit/unit/I18nTest.php` کامل‌بودن ترجمه، نبود متن فارسی خارج از gettext و نبود رشته ثابت فارسی در `admin.js` را بررسی می‌کند.

## ۹. ساخت بسته Runtime

```bash
composer build
```

`bin/build-plugin.sh` موارد زیر را انجام می‌دهد:

1. اجرای `php omniseller-hub/tests/test-release.php` برای هم‌راستایی نسخه هدر، `OSH_VERSION`، readme، changelog و نسخه اسکیما.
2. اجرای `php bin/build-pot.php --check`.
3. جمع‌آوری فایل‌های Runtime (`omniseller-hub.php`، `uninstall.php`، `readme.txt`، `LICENSE`، `includes/`، `assets/`، `languages/`) با حذف فایل‌های پنهان و `*.md`.
4. ساخت ZIP قطعی (تاریخ ثابت `2020-01-01`، ترتیب مرتب، حالت فایل یکسان) در `build/omniseller-hub-<version>.zip` و فایل `.sha256` همراه.
5. بررسی سلامت ZIP، ترتیب/فهرست دقیق ورودی‌ها، نبود مسیرهای توسعه (`tests/`, `docs/`, `vendor/`, `dist/`, `build/`, `.git/`، فایل‌های `.md`/`.zip`/`.sha256`/`.lock`/`.neon`/`.dist`) و وجود فایل‌های الزامی از جمله `LICENSE` و `languages/omniseller-hub.pot`.

آرشیوهای تاریخی `dist/` هرگز خوانده، بازنویسی یا حذف نمی‌شوند. `build/` در `.gitignore` است و خروجی آن نباید Commit شود.

## ۱۰. نسخه‌گذاری و انتشار

نسخه در این مکان‌ها باید یکسان باشد:

- هدر `omniseller-hub/omniseller-hub.php` (`Version:`)
- ثابت `OSH_VERSION`
- `Stable tag:` در `omniseller-hub/readme.txt`
- نخستین نسخه در `== Changelog ==` فایل `readme.txt` و `CHANGELOG.md`
- نسخه اسکیما (`OSH_Upgrades::VERSION`) هرگز نباید از نسخه افزونه جلوتر باشد

`omniseller-hub/tests/test-release.php` این هم‌راستایی را بررسی می‌کند. برای انتشار نسخه جدید:

1. نسخه‌ها، `CHANGELOG.md` و `readme.txt` را به‌روزرسانی کنید.
2. در صورت نیاز `composer pot` را اجرا کنید.
3. `composer check` را محلی اجرا کنید.
4. تغییرات را Commit و Push کنید (در صورت داشتن مجوز).
5. تگ `v<version>` را بسازید و Push کنید، یا گردش‌کار Release را با ورودی `version` اجرا (dispatch) کنید.

### گردش‌کار انتشار `.github/workflows/release.yml`

- محرک: Push تگ‌های `v*` یا `workflow_dispatch` با ورودی نسخه.
- نسخه را از Header افزونه می‌خواند و تطابق آن با تگ/ورودی را اجبار می‌کند.
- `composer check` (lint، POT، PHPStan، تست‌های واحد و legacy، ساخت بسته) را اجرا می‌کند.
- وجود ZIP و checksum را بررسی، `sha256sum -c` و `unzip -t` را اجرا و فهرست فایل‌های بسته را (الزامی‌ها و نبود فایل توسعه) در Python بررسی می‌کند.
- با `gh release create` نسخه GitHub Release را همراه ZIP و `.sha256` منتشر می‌کند.

> این گردش‌کار در این مخزن محلی اجرا/آزمون نشده است (نیازمند Push و GitHub Actions واقعی **NOT TESTED**). ابزارهای محلی هیچ Tag/Release/Push خودکاری انجام نمی‌دهند.

## ۱۱. چک‌لیست پیش از انتشار

- [ ] `composer check` محلی PASS (شامل lint، POT، PHPStan، unittest، legacy، build)
- [ ] تست‌های یکپارچه PHPUnit و WP-CLI روی نصب دورانداختنی PASS
- [ ] تست مرورگر Chromium/CDP روی نصب دورانداختنی PASS
- [ ] نسخه‌ها و changelog هم‌راستا (`test-release.php`) و اسکیما بی‌تغییر یا Migration تست‌شده
- [ ] POT به‌روز است (`composer pot:check`)
- [ ] فایل ZIP فقط فایل‌های Runtime را دارد و checksum آن ثبت شده است
- [ ] از دیتابیس/فایل‌های Production پشتیبان گرفته شده و هیچ تست یکپارچه‌ای روی فروشگاه واقعی اجرا نشده است
- [ ] محدودیت‌های باقی‌مانده در `KNOWN_LIMITATIONS.md` و `PHASE-10-REPORT.md` صادقانه ثبت شده‌اند

## ۱۲. عیب‌یابی توسعه

- `Run composer install ... vendor/bin/... missing`: وابستگی‌های توسعه نصب نیستند.
- خطای حافظه PHPStan در Termux: `php -d memory_limit=1G vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --no-progress`.
- `Refusing to use database ...`: نام دیتابیس تست باید شامل `test/qa/sandbox/ci` باشد.
- `languages/omniseller-hub.pot is out of date`: `composer pot` را اجرا و فایل POT را Commit کنید.
- `Missing required runtime file: LICENSE`: فایل مجوز باید در ریشه مخزن و پوشه افزونه موجود باشد.
