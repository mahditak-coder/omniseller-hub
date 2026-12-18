# گزارش فاز ۸ — عملکرد و مقیاس

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.13.0`
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، tag، ارسال واقعی به کانال/ایمیل، تغییر تنظیمات سرور/دیتابیس Production یا دست‌زدن به `dist/` و گزارش‌های تاریخی `docs/PHASE-*-REPORT.md`.
- **کامیت‌های کد/تست/سند:** `e2463cc` (batch اهداف و پیش‌نمایش کمپین)، `63cd62e` (سقف/توقف زودهنگام پیش‌نمایش قیمت و بارگذاری دسته‌ای)، `d9217c5` (حذف Query ترم/تنوع در کاتالوگ)، `6f9a9ab` (بارگذاری دسته‌ای کاربران عملیات)، `071ec42` (ایندکس‌های عملکردی و اسکیمای `1.13.0`)، `3685dd8` (حذف فونت بلااستفاده و Lazy Loading تصاویر)، `4822284` (تست‌های فاز ۸)، کامیت مستندات و کامیت این گزارش.

## ۱. اهداف فاز و وضعیت

| هدف فاز ۸ | اقدام انجام‌شده | نتیجه |
|---|---|---|
| حذف Queryهای سنگین / N+1 / Select بی‌سقف | حذف `wc_get_product()` به‌ازای هر محصول در `targetKeys()`/`expandTargetKeys()`/`preview()`/`targets()`/اعمال کمپین و در `applyPriceBatch()`؛ جایگزینی `channelPriceRow()` هر آیتم صفحه با یک Query دسته‌ای؛ بارگذاری دسته‌ای Termها و شمارش تنوع در کاتالوگ؛ `cache_users()` در فهرست عملیات | PASS محلی — جزئیات در `omniseller-hub/docs/PERFORMANCE.md` |
| سقف Select / توقف پیش‌نمایش خشک | پیش‌نمایش خشک `applyPriceBatch()` پس از دیدن یک ردیف معتبر بعد از سقف ۵۰۰ متوقف می‌شود؛ پیش‌نمایش دقیقاً روی سقف همچنان `truncated=false` می‌ماند | PASS — تست‌های سقف/truncated اضافه شد |
| صحت ترتیب صفحه‌بندی | افزودن `orderby=ID, order=ASC` به `targetKeys()` و `applyPriceBatch()`؛ رفع باگ واقعی تکرار/جاافتادگی صفحه‌ها در کاتالوگ بزرگ (۶٬۷۸۴–۷٬۰۲۵ کلید ناپایدار → ۱۰٬۰۰۰ کلید پایدار) | PASS |
| ایندکس‌های نسخه‌دار | افزودن ایندکس‌های ترکیبی برای Audit گزارش کمپین و بازه‌های تاریخ قیمت/Job/Batch؛ Migration نسخه `1.13.0` با تأیید ستون‌های واقعی از طریق `SHOW INDEX` | PASS محلی روی Fixture و تست‌ها؛ انتخاب بهینه‌ساز روی Production NOT TESTED |
| کش صحیح (نه کهنه) | عدم افزودن TTL/Transient جدید برای آمار مدیریتی؛ فقط Cache درون‌درخواست وردپرس و Cache ایستای `targetKeys` با flush موجود | PASS — هیچ عدد مدیریتی کش‌شده کهنه اضافه نشد |
| بارگذاری شرطی، کاهش بسته، Lazy Loading | تأیید/تست بارگذاری شرطی دارایی‌ها فقط روی صفحات افزونه؛ حذف `@font-face` وزن ۵۰۰ و فایل `Vazirmatn-Medium.woff2` (۵۱٬۱۲۸ بایت)؛ افزودن `loading="lazy" decoding="async"` به تصاویر پیش‌نمایش مدیریت؛ عدم تقسیم `admin.js` (۱۴٬۲۳۶ بایت) برای پرهیز از Request اضافه | PASS — بسته Runtime از ۳۸۱٬۶۴۱ به ۳۳۲٬۴۲۰ بایت (۲۹ فایل) |
| گزارش عملکرد با عدد Before/After | ایجاد `omniseller-hub/docs/PERFORMANCE.md` با روش، Fixture، جدول Query/زمان قبل و بعد، توضیح محدودیت‌ها و یادداشت‌های صادقانه | PASS |

## ۲. نتایج کلیدی Before/After (خلاصه)

میانه ۳ اجرای اندازه‌گیری‌شده پس از ۱ Warmup؛ دیتابیس Fixture قبل و بعد از Snapshot یکسان بازگردانی شد و Migration `1.12.0 → 1.13.0` اعمال شد. جزئیات کامل در `omniseller-hub/docs/PERFORMANCE.md`:

| سناریو | Query قبل → بعد | زمان قبل → بعد (ms) |
|---|---|---|
| پیش‌نمایش خشک قیمت | ۴۹۰ → ۴۵ | ۱۲٬۳۵۴٫۹۱ → ۹۳۷٫۴۶ |
| اعمال گروهی قیمت | ۶۱۰ → ۲۵۴ | ۸۴۰٫۳۹ → ۴۷۹٫۹۴ |
| پیش‌نمایش کمپین | ۳۳۶ → ۱۵ | ۴۱۹٫۳۹ → ۶۱٫۲۹ |
| اهداف کمپین | ۲۰٬۴۰۶ → ۳۰۹ | ۲۸٬۹۹۴٫۶۴ → ۴٬۶۳۴٫۴۵ |
| کاتالوگ محصولات | ۶۰ → ۴۱ | ۱۷۹٫۸۲ → ۱۳۷٫۱۱ |
| میز کار قیمت | ۷۵ → ۵۶ | ۲۳۳٫۵۰ → ۲۰۱٫۹۱ |

- خروجی کمپین پیش‌نمایش (۴۰ ردیف) Hash یکسان با قبل دارد (`c9938946…`).
- پیش‌نمایش خشک قیمت همچنان ۵۰۰ ردیف و `truncated=true` برمی‌گرداند؛ ترتیب اکنون ID صعودی قطعی است و Hash ردیف‌ها به‌دلیل اصلاح ترتیب متفاوت است.
- صفحاتی که Query آن‌ها تغییر نکرده (داشبورد، گزارش‌ها، سفارش‌ها، تاریخچه) نوسان زمانی محیط محلی دارند و در گزارش صادقانه ثبت شده‌اند.

## ۳. تغییرات اصلی کد

### الف) کمپین‌ها (`includes/class-osh-campaigns.php` و `includes/class-osh-utils.php`)

- `OSH_Utils::variationChildren()`: Query گروهی تنوع‌ها بر اساس `post_parent IN (...)`، فقط `product_variation` منتشرشده/خصوصی با ترتیب `menu_order, ID`.
- `OSH_Utils::primeProductCaches()`: پر کردن دسته‌ای Post/Meta/Term cache با `_prime_post_caches()`.
- `targetKeys()`: حذف `wc_get_product()` هر محصول، استفاده از `variationChildren()` و ترتیب صریح `ID ASC`؛ جلوگیری از ناپایداری مرز صفحه‌ها و از دست رفتن تشخیص تعارض.
- `expandTargetKeys()`/`targets()`/`preview()`/مسیر اعمال: دریافت دسته‌ای کش محصولات و `channel_prices` صفحه (`channelPriceMap()`)؛ در `targets()`/`apply` نیز کش محصولات پیش از ساخت آیتم‌ها Warm می‌شود.

### ب) قیمت و کاتالوگ (`omniseller-hub.php`)

- `applyPriceBatch()`: بارگذاری دسته‌ای تنوع‌های هر صفحه و Warm کردن کش؛ توقف `dryRun` پس از عبور از سقف پیش‌نمایش با حفظ معنای `truncated` در حالت دقیقاً برابر سقف؛ ترتیب `ID ASC`.
- `pagePricing()`: محاسبه یک‌باره نام دسته‌ها با `update_object_term_cache()` + `get_the_terms()` و شمارش تنوع‌ها با `variationChildren()`؛ حذف `wp_get_post_terms()`/`get_children()` از حلقه هر سطر.

### ج) عملیات (`includes/class-osh-operations.php`)

- `list()` و `actors()`: `cache_users()` برای شناسه‌های بازیگر یک‌بار به‌صورت دسته‌ای.

### د) اسکیما و ارتقا (`omniseller-hub.php` و `includes/class-osh-upgrades.php`)

- ایندکس‌های جدید در `installBase()`:
  - `osh_audit`: `campaign_lookup (object_type, action, object_id)`
  - `osh_price_history`: `campaign_lookup (rule_id, batch_id, status)` و `created_at (created_at)`
  - `osh_jobs`: `created_at (created_at)`
  - `osh_batches`: `created_at (created_at)`
- `OSH_Upgrades::VERSION = '1.13.0'` و گام `1.13.0 => queryPerformance` که پس از `installBase()` ستون‌های ایندکس‌ها را با `SHOW INDEX` بررسی می‌کند و در صورت مغایرت خطا می‌دهد.

### هـ) دارایی‌ها و تصاویر

- حذف وزن ۵۰۰ فونت Vazirmatn از `assets/admin.css`، حذف فایل `assets/fonts/Vazirmatn-Medium.woff2`، به‌روزرسانی `assets/fonts/README.md` و تست مرورگر به سه وزن ۴۰۰/۶۰۰/۷۰۰.
- افزودن `loading="lazy" decoding="async"` به تصاویر پیش‌نمایش عکس/رسانه/قالب در صفحات مدیریت.
- بارگذاری شرطی `admin.css`/`admin.js`/`dashicons` فقط برای صفحات افزونه و `front.css` فقط صفحات مرتبط WooCommerce/محصول حفظ و تست شد.

## ۴. تست‌ها و مستندات

- `tests/phpunit/unit/PerformanceMetadataTest.php`: سه وزن فونت/نبود Medium، صفات Lazy تصاویر، وجود ایندکس‌های `1.13.0`.
- `tests/phpunit/integration/PerformanceTest.php`: ستون‌های واقعی ایندکس با `SHOW INDEX`؛ ترتیب/کش/سقف Query `targetKeys()` و `applyPriceBatch()`؛ `truncated` دقیق؛ بارگذاری شرطی دارایی‌ها.
- تست‌های ثابت قبلی شامل `tests/integration/test-remediation-queries.php` (`osh_method_body()`، `'paginate' => true`، `osh_campaign_max_target_pages`، `osh_reconcile_page_size`، `data-osh-filter-select`) و بررسی همه هندلرهای `admin_post_osh_*` حفظ و PASS شدند.
- مستندات `omniseller-hub/docs/PERFORMANCE.md`، `KNOWN_LIMITATIONS.md`، `TESTING.md`، `TEST_COVERAGE.md`، `SECURITY.md` و `readme.txt` به‌روزرسانی شدند؛ `docs/SECURITY_AUDIT.md` و گزارش‌های تاریخی دست‌نخورده ماندند.

## ۵. شواهد تست نهایی (اجرای محلی)

| بررسی | نتیجه واقعی |
|---|---|
| `bash bin/lint.sh` (syntax PHP/JS + PHPCS متمرکز) | **PASS** |
| PHPStan سطح ۵ با `phpVersion: 80000` | **PASS — ۰ خطا** (هشدار محیطی بارگذاری turbo extension در Termux) |
| Parser نحو PHP 8.0 روی فایل‌های PHP افزونه/تست | **PASS — ۷۸ فایل، ۰ خطا** |
| PHPUnit unit | **PASS — ۲۷ تست، ۲۱۵ assertion** |
| PHPUnit integration (PHP 8.5.13 / WP 7.2 / WC 11.3.2 / `osh_phpunit_test`) | **PASS — ۲۹ تست، ۳۸۹ assertion** |
| تست‌های واحد قدیمی | **PASS — ۵ فایل، ۰ شکست** |
| مجموعه‌های یکپارچه WP-CLI (HPOS فعال) | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| بنچمارک Before/After روی `osh_perf_test` (بازگردانی Snapshot یکسان) | **PASS — جدول کامل در `omniseller-hub/docs/PERFORMANCE.md`** |
| `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.13.0.zip`، ۲۹ فایل Runtime، ۳۳۲٬۴۲۰ بایت، SHA-256: `8eaea83039d7b276bc2fc0903992a416a11ce882d6e67196446ab570a46cab01`** |

## ۶. موارد BLOCKED / NOT TESTED (صادقانه)

- **بنچمارک Production و بار واقعی:** اعداد فقط روی Fixture محلی Termux/MariaDB (PHP 8.5.13، WP 7.2، WC 11.3.2) هستند. ترافیک همزمان واقعی، Object Cache خارجی (Redis/Memcached)، MySQL نسخه متفاوت، هاست اشتراکی/کند، افزونه‌های شخص ثالث و Core Web Vitals واقعی **NOT TESTED** است.
- **انتخاب ایندکس‌ها توسط بهینه‌ساز:** در `EXPLAIN` محلی ایندکس‌های `audit campaign_lookup` و `jobs/batches created_at` انتخاب شدند، اما برای Query `price_history` با `batch_id LIKE 'cmp_%'` همان ایندکس `batch_id` انتخاب شد؛ بهبود واقعی روی حجم بزرگ Production تضمین‌شده نیست و **NOT TESTED** است.
- **پوشش مرورگر:** تست مرورگر Chromium/CDP محلی همچنان به‌دلیل `ERR_CONNECTION_REFUSED` هارنس **BLOCKED/NOT TESTED** است؛ تست از ۴ وزن فونت به ۳ وزن به‌روزرسانی شد اما اجرای تازه انجام نشد. مرورگرهای غیر Chromium و دسترس‌پذیری کامل **NOT TESTED** است.
- **حداقل نسخه‌ها و ماتریس کامل:** اجرای واقعی روی PHP 8.0، WordPress 6.0، WooCommerce 8.0، WooCommerce 9.x و MySQL قدیمی‌تر **NOT TESTED** است؛ فقط تحلیل/Parser PHP 8.0 و اجرای محلی نسخه‌های بالاتر انجام شد.
- **سرویس‌های زنده و زیرساخت:** ارسال واقعی تلگرام/بله، Rate limit واقعی، SMTP/تحویل ایمیل واقعی، Checkout/پرداخت واقعی، Cron/Action Scheduler روی هاست واقعی، مجوز فایل‌ها/TLS/WAF/پیکربندی سرور، Uninstall روی Production، مهاجرت HPOS↔Legacy و تست نفوذ مستقل **BLOCKED/NOT TESTED** هستند.
- **CI و انتشار:** هیچ push، Deploy، Tag یا Release انجام نشد؛ اجرای واقعی GitHub Actions پس از push **NOT TESTED** است و اسناد/`dist/` قدیمی دست‌نخورده ماندند.
- **ارتقای Production به `1.13.0`:** Migration ایندکس‌ها روی Fixture محلی و تست‌های ارتقا PASS شد، اما اجرای آن روی دیتابیس واقعی بدون Backup و پنجره مجاز مالک انجام نمی‌شود و **NOT TESTED** است.

## ۷. کامیت‌های فاز ۸

- `e2463cc` — `perf(campaigns): batch target and preview product queries`
- `63cd62e` — `perf(pricing): bound dry-run preview and batch product loads`
- `d9217c5` — `perf(pricing): avoid per-row term and variation queries in catalog`
- `6f9a9ab` — `perf(operations): batch-load actor users`
- `071ec42` — `feat(db): add query performance indexes for schema 1.13.0`
- `3685dd8` — `perf(assets): drop unused font weight and lazy-load admin preview images`
- `4822284` — `test(phase8): cover performance indexes, query bounds and asset payloads`
- کامیت مستندات/گزارش: `docs: document Phase 8 performance and scale`

## ۸. معیارهای پذیرش فاز ۸

- [x] Queryهای سنگین/N+1 در مسیرهای داغ (کمپین، قیمت، کاتالوگ، عملیات) حذف/محدود شدند و اعداد Before/After ثبت شد.
- [x] Selectها محدود/صفحه‌بندی‌شده باقی ماندند و پیش‌نمایش خشک پس از سقف ۵۰۰ ردیف متوقف می‌شود.
- [x] ترتیب صفحه‌بندی قطعی شد و باگ ناپایداری اهداف کمپین رفع شد؛ خروجی معنایی کمپین حفظ شد.
- [x] Cache صحیح (درون‌درخواست/ایستا با flush) استفاده شد و TTLهای کهنه مدیریتی اضافه نشد.
- [x] بارگذاری شرطی دارایی‌ها تأیید/تست شد، فونت بلااستفاده حذف شد، تصاویر Lazy شدند و تصمیم عدم تقسیم `admin.js` مستند شد.
- [x] ایندکس‌های نسخه‌دار با Migration `1.13.0` و بررسی واقعی `SHOW INDEX` اضافه و تست شدند.
- [x] `PERFORMANCE.md` با روش، اعداد Query/زمان قبل و بعد، محدودیت‌ها و یادداشت‌های صادقانه نوشته شد.
- [x] تست‌های واحد/یکپارچه جدید اضافه شد و همه لایه‌های محلی (lint، PHPStan، PHP 8.0 Parser، PHPUnit، legacy unit/integration، build) سبزند.
- [x] مستندات محدودیت‌ها/تست/پوشش/امنیت/readme و گزارش فاز به‌روزرسانی شدند؛ `dist/`، اسناد تاریخی، `SECURITY_AUDIT.md` و فایل‌های خارج از دامنه دست‌نخورده ماندند.
- [x] تغییرات در کامیت‌های کوچک مستقل با Conventional Commits ثبت شدند؛ بدون push/deploy/tag/release.
