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
