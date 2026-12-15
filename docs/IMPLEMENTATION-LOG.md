# Implementation Log

## Phase 0 — Audit only (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** هیچ.
- **تغییرات Schema/Migration:** هیچ.
- **تغییرات داده فروشگاه:** هیچ (تست‌ها فقط روی نصب دورانداختنی `osh_ci_repro` اجرا شدند).
- **مستندات افزوده‌شده:**
  - `docs/MASTER-ARCHITECTURE-IMPLEMENTATION-PLAN.md`
  - `docs/PHASE-0-AUDIT-REPORT.md`
  - `docs/PROJECT-STATUS.md`
  - `docs/PROJECT-ROADMAP.md`
  - `docs/QUALITY-REPORT.md`
  - `docs/IMPLEMENTATION-LOG.md`
  - `docs/DECISIONS/README.md`
- **علت:** اجرای Phase 0 قرارداد Master Architecture؛ ثبت شواهد و برنامه Phase 1.
- **تست‌ها:** lint، ۶۳ تست واحد، ۹۳ تست یکپارچه، ۲۴ تست مرورگر، CI موفق.
- **نتیجه:** Phase 0 COMPLETE؛ Phase 1 پیشنهاد شد و منتظر تأیید است.
- **Commit:** ثبت مستندات روی شاخه `phase-0-audit` (برای SHA دقیق: `git log --oneline -1`).

## Phase 1 — Financial and scheduling safety (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** ۵ فایل PHP افزونه (بدون Schema/Migration).
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-utils.php`، `includes/class-osh-pricing.php`، `includes/class-osh-batches.php`، `tests/integration/test-phase1.php` (جدید)، `tests/test-pricing.php`، `tests/test-utils.php`.
- **علت:** رفع F-01، F-02، F-03 (کاهش ریسک)، F-04، F-05، F-09 و ایزوله‌سازی جزئی F-08.
- **تست‌ها:** lint، واحد ۷۰/۷۰، یکپارچه ۱۱۴/۱۱۴، مرورگر ۲۴/۲۴.
- **نتیجه:** PARTIALLY COMPLETE؛ پردازش موازی آیتم‌های Batch به Phase 3 منتقل شد.
- **گزارش:** `docs/PHASE-1-REPORT.md`.
- **Commit:** روی شاخه `phase-1-financial-safety` (برای SHA: `git log --oneline -1`).

## Phase 2 — Central inventory and canonical orders (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** کلاس‌های جدید `OSH_Orders` و `OSH_Channel_State`، هوک‌ها و UI؛ Migration نسخه `1.4.0` برای جدول `channel_product_state`.
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-orders.php`، `includes/class-osh-channel-state.php`، `includes/class-osh-upgrades.php`، `uninstall.php`، `readme.txt`، `tests/integration/test-phase2.php`، `tests/run-integration.sh`.
- **علت:** انتساب منبع سفارش، سفارش دستی Canonical، وضعیت محصول در کانال و بررسی semantics موجودی بدون کسر دوباره.
- **تست‌ها:** lint، واحد ۷۰/۷۰، یکپارچه ۱۳۳/۱۳۳، مرورگر ۲۴/۲۴.
- **نتیجه:** Scope درخواستی COMPLETE؛ حذف تخصیص/چند انبار باز و نیازمند تصمیم است.
- **گزارش:** `docs/PHASE-2-REPORT.md`.
- **Commit:** روی شاخه `phase-2-inventory-orders` (برای SHA: `git log --oneline -1`).

## Phase 3 — Operation Center (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** مدل خواندن یکپارچه `OSH_Operations`، وضعیت `unknown` و تطبیق دستی، Correlation/Actor در دو صف، UI مرکز عملیات؛ Migration `1.5.0` برای ستون‌های `jobs` و `batches`.
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-operations.php`، `includes/class-osh-batches.php`، `includes/class-osh-connectors.php`، `includes/class-osh-upgrades.php`، `readme.txt`، `tests/integration/test-phase3.php`، `tests/run-integration.sh`.
- **علت:** مشاهده‌پذیری یکپارچه، تفکیک Unknown از Failed، تطبیق دستی و جلوگیری از Retry کورکورانه.
- **تست‌ها:** lint، واحد ۷۰/۷۰، یکپارچه ۱۵۳/۱۵۳، مرورگر ۲۴/۲۴.
- **نتیجه:** Scope درخواستی COMPLETE؛ ادغام فیزیکی صف‌ها و پردازش موازی Batch نیازمند ADR جداگانه است.
- **گزارش:** `docs/PHASE-3-REPORT.md`.
- **Commit:** روی شاخه `phase-3-operation-center` (برای SHA: `git log --oneline -1`).

## Phase 4 — Channel synchronization and connector feasibility (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** Connector تلگرام با ویرایش پیام و Dedupe، ماتریس قابلیت‌ها، چرخه عمر وضعیت کانال؛ Migration `1.6.0`.
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-connectors.php`، `includes/class-osh-channel-state.php`، `includes/class-osh-upgrades.php`، `readme.txt`، `tests/integration/test-phase4.php`، `tests/run-integration.sh`، `docs/BALE-FEASIBILITY.md`.
- **علت:** همگام‌سازی کنترل‌شده قیمت/موجودی با همان پیام تلگرام، جلوگیری از ارسال تکراری و اعلام صریح قابلیت‌ها.
- **تست‌ها:** lint، واحد ۷۰/۷۰، یکپارچه ۱۷۱/۱۷۱، مرورگر ۲۴/۲۴.
- **نتیجه:** Scope درخواستی COMPLETE؛ کانال زنده و بله BLOCKED/امکان‌سنجی.
- **گزارش:** `docs/PHASE-4-REPORT.md`.
- **Commit:** روی شاخه `phase-4-channel-sync` (برای SHA: `git log --oneline -1`).

## Phase 5 — Catalog, bulk operations and channel pricing (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** کاتالوگ فیلترشدنی و انتخاب گروهی، ورودی `productIds` در Batch قیمت، حالت قیمت مستقیم کانال، Resolver اولویت قیمت و اصلاح مبنای کمپین کانال.
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-pricing.php`، `includes/class-osh-campaigns.php`، `assets/admin.js`، `readme.txt`، `tests/test-pricing.php`، `tests/integration/test-phase5.php`، `tests/run-integration.sh`.
- **علت:** عملیات گروهی انتخاب‌محور و ایمن، قیمت کانال اختیاری و جلوگیری از انباشت/تداخل قیمت.
- **تست‌ها:** lint، واحد ۷۵/۷۵، یکپارچه ۱۸۷/۱۸۷، مرورگر ۲۴/۲۴.
- **نتیجه:** Scope درخواستی COMPLETE؛ ثبت آیتم‌به‌آیتم اعمال قوانین کانال در Operation Center نیازمند Schema است.
- **گزارش:** `docs/PHASE-5-REPORT.md`.
- **Commit:** روی شاخه `phase-5-catalog-pricing` (برای SHA: `git log --oneline -1`).

## Phase 7A — Safety & Readiness (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** فقط کد افزونه در مخزن؛ هیچ تغییری روی فروشگاه واقعی، کلون QA قدیمی یا سرویس بیرونی انجام نشد.
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-campaigns.php`، `includes/class-osh-connectors.php`، `includes/class-osh-automation.php`، `includes/class-osh-upgrades.php`، `readme.txt`، `tests/integration/test-phase7a.php` (جدید)، `tests/integration/test-phase1.php`، `test-phase5.php`، `test-phase6.php`، `test-upgrade.php`، `tests/run-integration.sh`، `tests/browser/cdp-smoke.mjs`، مستندات `docs/` و `omniseller-hub/docs/`، و ADRهای ۰۱۰ تا ۰۱۲.
- **Schema/Migration:** نسخه `1.9.0` ستون‌های `owner_type varchar(20) NOT NULL DEFAULT ''` و `owner_id bigint unsigned NOT NULL DEFAULT 0` و ایندکس `owner (owner_type, owner_id)` را به `channel_prices` اضافه می‌کند. `installBase()` ستون‌ها را بررسی می‌کند، `OSH_Plugin::backfillChannelOwners()` فقط ردیف‌های دارای `owner_type` خالی را دسته‌بندی می‌کند (کمپین در حال اجرا با تاریخچه Applied و قیمت منطبق → campaign؛ قاعده واقعی همان کانال بدون تاریخچه کمپین → rule؛ بقیه از جمله ارجاع کمپین منقضی/قاعده حذف‌شده → manual با `rule_id=0`). Jobهای قدیمی با `attempts>0` و خطای `^HTTP 5[0-9][0-9]` به `unknown` با `next_attempt_at=NULL` تبدیل می‌شوند. هیچ داده‌ای حذف نمی‌شود و Backfill تکراری Idempotent است.
- **رفتارهای کلیدی:** HTTP 5xx/Timeout در اولین تلاش `unknown` و بدون Retry خودکار؛ Enqueue تکراری تا تطبیق دستی مسدود؛ HTTP 429 همچنان Retry زمان‌بندی‌شده و HTTP 400 `failed` است. آزمایش اتصال تلگرام `getMe`، `getChat` و `getChatMember` را بررسی و دسترسی انتشار کانال/گروه (شامل Restricted با `can_send_messages`) را تأیید/رد می‌کند و هیچ پیام آزمایشی نمی‌فرستد؛ توکن از خطاها حذف می‌شود. اعمال کمپین/قاعده/Undo مالکیت صریح می‌نویسد یا محافظت می‌کند. پایان کمپین فقط ردیف‌های متعلق به همان کمپین را مدیریت می‌کند: قاعده فعال کانال را بازمحاسبه می‌کند، در غیر این صورت قیمت قبلی را دستی بازمی‌گرداند، در نبود تاریخچه/تغییر بیرونی مالکیت را آزاد و قیمت را حفظ می‌کند. اقدام اتوماسیون واقعاً `wp_mail` را صدا می‌زند و `sent`/`failed` + خطا را ثبت می‌کند؛ ردیف‌های قدیمی بدون وضعیت «نامشخص (ثبت قدیمی)» نمایش داده می‌شوند.
- **تست‌ها:** PHP lint ۳۵ فایل PASS؛ JS syntax ۲ فایل PASS؛ واحد ۷۵/۷۵؛ یکپارچه ۲۵۹/۲۵۹ در ۱۵ مجموعه (شامل Phase 7A ۵۹/۵۹ و Upgrade ۱۱/۱۱) روی `osh_ci_repro`؛ مرورگر Chromium/CDP ۲۸/۲۸ PASS با ۱ گروه شرطی SKIP روی سرور موقت `127.0.0.1:8097`. همه تست‌ها روی نصب دورانداختنی اجرا شدند.
- **تست‌های انجام‌نشده/مسدود:** ارسال زنده تلگرام BLOCKED؛ بله پیاده‌سازی نشده؛ پذیرش ترب NOT TESTED؛ HPOS غیرفعال، مقیاس ۱۰k، بازبینی امنیتی مستقل، PHPCS/WPCS، Action Scheduler روی میزبان واقعی، Fixture واقعی نسخه‌های قدیمی و تحویل واقعی ایمیل NOT TESTED.
- **نتیجه:** Scope Phase 7A **IMPLEMENTED و آماده بازبینی انسانی**؛ Phase 7B آغاز نشد؛ Release Gateهای تجاری همچنان باز هستند.
- **گزارش:** `docs/PHASE-7A-REPORT.md`.
- **Commit:** روی شاخه `phase-7a-safety-readiness` (برای SHA دقیق: `git log --oneline -1`).

## Phase 6 — Product workspace and operational UX (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** Workspace محصول، Partial SKU، ماندگاری انتخاب گروهی (sessionStorage)، اصلاح مبنای کمپین Variation، اسکرول جدول‌های عریض.
- **فایل‌ها:** `omniseller-hub.php`، `includes/class-osh-campaigns.php`، `includes/class-osh-operations.php`، `assets/admin.js`، `assets/admin.css`، `tests/browser/cdp-smoke.mjs`، `.github/workflows/tests.yml`، `tests/integration/test-phase6.php`، `readme.txt`.
- **علت:** تجربه منسجم محصول‌محور و پوشش کمپین Variation بدون تغییر مالی غیرضروری.
- **تست‌ها:** lint، JS syntax، واحد ۷۵/۷۵، یکپارچه ۱۹۸/۱۹۸، مرورگر ۲۷/۲۷.
- **نتیجه:** Scope درخواستی COMPLETE؛ ADR-009 برای انتقال قوانین کانال به Batch پیشنهاد شد.
- **گزارش:** `docs/PHASE-6-REPORT.md`.
- **Commit:** روی شاخه `phase-6-product-workspace` (برای SHA: `git log --oneline -1`).

## Phase 7B — Reports, Campaign Lifecycle & Notification Truthfulness (۱۵ دسامبر ۲۰۲۶)

- **تغییرات Production:** فقط کد و مستندات مخزن؛ هیچ تغییری روی فروشگاه واقعی، کلون QA قدیمی، داده Production یا سرویس بیرونی انجام نشد. هیچ ایمیل/پیام تلگرام واقعی ارسال و هیچ Secret/توکنی ثبت/چاپ نشد.
- **فایل‌ها:** `includes/class-osh-reports.php` (جدید)، `includes/class-osh-automation.php`، `omniseller-hub.php`، `tests/test-reports.php` (جدید)، `tests/integration/test-phase7b.php` (جدید)، `tests/integration/test-phase7a.php`، `tests/run-integration.sh` (افزودن مجموعه phase7b)، `tests/browser/cdp-smoke.mjs`، `readme.txt`، مستندات `docs/` و `omniseller-hub/docs/`.
- **Schema/Migration:** **هیچ.** بدون جدول/ستون/ایندکس/Backfill/Migration یا افزایش نسخه؛ نسخه افزونه و `OSH_Upgrades::VERSION` روی `1.9.0` باقی ماند.
- **رفتارهای کلیدی:**
  - `OSH_Reports::salesReport()` گزارش Canonical WooCommerce را فقط‌خواندنی و با `wc_get_orders()`/CRUD Data Store و بدون SQL مستقیم روی جدول سفارش تولید می‌کند. مرز روز محلی سایت به UTC تبدیل می‌شود؛ وضعیت‌های شامل `processing/completed/refunded` و خارج `pending/on-hold/failed/cancelled/draft/trash/custom` هستند؛ ناخالص/بازپرداخت/خالص و تعداد سفارش به تفکیک ارز محاسبه می‌شود؛ صفحه‌بندی ۱۰۰ سفارش × حداکثر ۱۰۰ صفحه (۱۰٬۰۰۰) با پرچم `truncated` و متن «گزارش ناقص» در UI. بدون سود/حاشیه/ارزش انبار و بدون فروش کانال؛ فیلتر کانال روی بخش فروش اعمال نمی‌شود.
  - `OSH_Reports::campaignReport()` از وضعیت صریح کمپین، تاریخچه `rule_id`/`batch_id LIKE 'cmp_%'`، مالکیت `owner_type='campaign'` و Auditهای `campaign_applied`/`campaign_ended`/`campaign_failed` استفاده می‌کند. applied/undone/skipped/failed/مالکیت و علت‌های «نیازمند بررسی» صریح‌اند؛ کمپین پایان/لغوشده بدون شاهد، با ردیف applied/مالکیت باقی‌مانده، تاریخچه ناشناخته، یا ناسازگاری ادعای Audit (restored > undone یا applied > کل تاریخچه) هرگز موفق فرض نمی‌شود. فیلتر کانال شمارش‌ها را محدود می‌کند اما بررسی Unresolved کل کمپین را می‌سنجد. آخرین Audit با Groupwise Maximum (`MAX(id)` به ازای `object_id, action`) خوانده می‌شود و سقف ۱۰۰ کمپین با `truncated` اعمال می‌شود. خطاهای اعمال/پایان در مسیرهای دستی، زمان‌بندی و Catch-up با Audit `campaign_failed` و پیام پاک‌سازی‌شده ثبت می‌شوند.
  - اعلان‌ها: ردیف `attempted` پیش از `wp_mail` درج و سپس به `accepted` (فقط با خروجی `true`) یا `failed` (با خطای پاک‌سازی‌شده/محدودشده) به‌روزرسانی می‌شود؛ `delivery_confirmed` هرگز از `wp_mail` ساخته نمی‌شود. گزارش/UI وضعیت‌های `queued/attempted/accepted/failed/delivery_confirmed/unknown` را تفکیک می‌کنند؛ رکوردهای قدیمی `sent`/`delivered` به `accepted` و رکوردهای بدون وضعیت به `unknown` نگاشت می‌شوند. گزارش اعلان حداکثر ۲۰۰ ردیف اخیر است؛ هیچ صف پایدار/Retry/حلقه ارسال مجدد اضافه نشد.
  - دسترسی/پاک‌سازی: `shell()` و صفحه گزارش‌ها Capability `manage_woocommerce` را بررسی می‌کنند؛ `reportFilters()` تاریخ تقویمی معتبر و سقف ۳۶۶ روز را اعمال می‌کند؛ Queryها Prepared و خروجی‌ها Escape شده‌اند؛ بدون PII مشتری و بدون Endpoint عمومی جدید.
- **تحلیل Query/کارایی:** گزارش فروش حداکثر ۱۰۰ صفحه × ۱۰۰ سفارش را با `wc_get_orders()` می‌خواند (بدون Query نامحدود محصول/سفارش؛ هر سفارش `get_total_refunded()` دارد که در سقف ۱۰٬۰۰۰ سفارش نیازمند بنچمارک است). گزارش کمپین حداکثر ۱۰۰ ردیف با Queryهای تجمیعی محدود به شناسه‌های همان کمپین‌ها و Groupwise Maximum برای Audit دارد؛ گزارش اعلان یک Query با `LIMIT 200`.
- **تست‌ها:** PHP lint ۳۸ فایل PASS؛ JS syntax ۲ فایل PASS؛ واحد ۱۰۴/۱۰۴ در ۵ فایل (شامل `test-reports.php` ۲۹/۲۹)؛ یکپارچه ۳۰۷/۳۰۷ در ۱۶ مجموعه (شامل Phase 7B ۴۸/۴۸، Phase 7A ۵۹/۵۹ و Upgrade ۱۱/۱۱) روی `osh_ci_repro` با PHP 8.5.13 / WordPress 7.2 / WooCommerce 11.3.2 / MariaDB 13.1.2 / HPOS فعال؛ مرورگر Chromium/CDP ۳۰/۳۰ PASS با ۱ گروه شرطی SKIP («ماندگاری انتخاب گروهی») روی سرور موقت `127.0.0.1:8097`، بدون خطای JS/شبکه. CI run `49595221487` روی Commit `07e4ef2b51300ffcca349ea54d67823f947b8dbf` در هر سه Job PASS شد.
- **تست‌های Mock/مسدود/انجام‌نشده:** `wp_mail` با `pre_wp_mail`، سقف/خطای Query سفارش با `woocommerce_order_query`، تلگرام با `pre_http_request` (از فازهای قبل) Mock شدند؛ هیچ ارسال واقعی انجام نشد. تلگرام زنده BLOCKED؛ تحویل واقعی ایمیل NOT TESTED/BLOCKED؛ بله پیاده‌سازی نشده؛ ترب خارج از Scope؛ HPOS غیرفعال (Release Gate اجباری)، بنچمارک ۱۰k محصول/سفارش، بازبینی امنیتی مستقل، PHPCS/WPCS، Action Scheduler واقعی، Fixtureهای ارتقای واقعی، Uninstall واقعی، مرورگرهای غیر Chromium، Checkout/پرداخت واقعی و محدودیت نرخ فید NOT TESTED.
- **نتیجه:** Scope Phase 7B **IMPLEMENTED و آماده بازبینی/پذیرش انسانی**؛ Phase 8 آغاز نشد؛ Release Gateهای تجاری همچنان باز هستند.
- **گزارش:** `docs/PHASE-7B-REPORT.md`.
- **Commit کد:** `07e4ef2b51300ffcca349ea54d67823f947b8dbf` روی شاخه `phase-7b-reports-notifications` (Commit مستندات در ادامه همین شاخه).


## Remediation RC Audit (۱۵ دسامبر ۲۰۲۶)

- **شاخه:** `remediation/rc-audit-2026-12-15` (مبنا: `c70bf08`؛ بدون Rewrite تاریخچه).
- **تغییرات Production:** فقط کد، تست‌ها و مستندات مخزن؛ فروشگاه واقعی، کلون QA قدیمی، داده Production و سرویس‌های بیرونی لمس نشدند. هیچ ایمیل/پیام تلگرام واقعی ارسال و هیچ Secret/توکن واقعی ثبت/چاپ نشد.
- **Schema/Migration:** **هیچ.** بدون تغییر جدول/ستون/ایندکس/Backfill/Migration یا نسخه؛ نسخه `1.9.0` باقی ماند.
- **Commitها:** `4ff694c` (CD-01/CD-03 چرخه کمپین)، `c470863` (CD-04/CD-05 اتوماسیون/اعلان)، `0fd1262` (CD-07/CD-08 Torob)، `cc40537` (CD-02 مالکیت کمپین)، `dad24c2` (CD-06 jdate)، `02e4cfe` (CD-09 تلگرام)، `78180bb` (CD-11 CSV)، `09e63a2` (CD-10 lifecycle/uninstall)، `aa52447` (CD-12 صفحه‌بندی Query/Reconcile).
- **رفتارهای کلیدی:** Apply/End کمپین سریال و ژورنالی با Catch-up/محافظت حذف؛ مالکیت پیش‌فرض کمپین `skip` با Opt-in صریح بازنویسی؛ `block_channel` نرم با حفظ قیمت و آزادسازی خودکار؛ Cooldown و شمارنده‌های اعلان؛ Torob منسوخ/410 پیش‌فرض با Rate Limit و هدر کلید ذخیره‌شده و حفظ داده؛ `jdate` با Timezone سایت؛ تأیید تلگرام مبتنی بر Fingerprint و Redaction توکن؛ CSV امن؛ پاک‌سازی Deactivation/Uninstall اختیاری؛ Reconcile و Queryهای کاتالوگ صفحه‌بندی‌شده.
- **تست‌ها:** PHP lint ۴۴ فایل PASS؛ تست واحد ۱۰۷/۱۰۷ در ۵ فایل؛ یکپارچه ۳۸۲/۳۸۲ در ۲۲ مجموعه روی `runtime/ci-repro` دورانداختنی (PHP 8.5.13 / WordPress 7.2 / WooCommerce 11.3.2 / HPOS فعال)، شامل شش مجموعه جدید Remediation (۱۴+۱۱+۸+۱۴+۱۴+۷)؛ `security` ۱۶/۱۶ PASS.
- **انجام‌نشده/مسدود:** CI این شاخه NOT RUN؛ مرورگر پس از اصلاحات NOT RERUN؛ HPOS غیرفعال، بازبینی امنیتی مستقل/Pentest، PHPCS/WPCS، بنچمارک ۱۰k و ایندکس Audit، Fixture واقعی ارتقا، Action Scheduler میزبان واقعی، Uninstall مخرب واقعی + Backup/Restore، مرورگر غیر Chromium/دسترس‌پذیری، Checkout/پرداخت واقعی، حداقل نسخه‌های WP/WC/PHP، پذیرش بازارگاه Torob، تلگرام زنده (BLOCKED) و SMTP واقعی (BLOCKED/NOT TESTED).
- **نتیجه:** **اصلاحات انجام شده ولی هنوز آماده انتشار نیست**؛ Phase 8 آغاز نشد و هر اقدام Production/Release نیازمند مجوز صریح مالک است.
- **گزارش:** `docs/RC-REMEDIATION-2026-12-15.md`.
