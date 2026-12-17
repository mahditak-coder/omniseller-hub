# ممیزی فاز ۰ — OmniSeller Hub

- **تاریخ ممیزی:** 2026-12-17
- **نسخه افزونه:** `1.11.1` (هدر افزونه و `OSH_VERSION`)، نسخه اسکیمای دیتابیس: `1.11.0`
- **شاخه جاری:** `feature/torob-removal-bale-support` در `fc4c5e0`
- **محدوده:** فقط ممیزی؛ هیچ کد افزونه‌ای در این فاز تغییر نکرد و فقط همین گزارش اضافه شده است.
- **حداکثر اطلاعات محرمانه:** هیچ توکن، رمز، کلید یا داده حساسی در این گزارش ثبت نشده است.

---

## ۱. خلاصه اجرایی

OmniSeller Hub یک افزونه وردپرس/ووکامرس برای مدیریت چندکاناله محصول، قیمت، موجودی، انتشار در تلگرام/بله، سفارش و گزارش است. پایه‌های امنیتی و چرخه عملیات (nonce/capability، قفل‌های دیتابیس، صف با تلاش مجدد، HPOS، uninstall اختیاری) در جای خود هستند؛ اما بر اساس کد فعلی، مخزن **هنوز آماده فروش نیست** و چند مانع جدی P0 دارد:

1. **حذف پیام منتشرشده از تلگرام/بله کار نمی‌کند:** job `unpublish_product` ساخته می‌شود اما در پردازش صف رد می‌شود و هرگز `deleteMessage` صدا زده نمی‌شود.
2. **Race Condition در dedupe صف:** درج job با الگوی SELECT سپس INSERT و بدون قید یکتای دیتابیس انجام می‌شود و دو اجرای همزمان می‌توانند job تکراری بسازند.
3. **بارگذاری کامل کاتالوگ در چند صفحه مدیریت:** چندین صفحه با `limit => -1` کل محصولات را در یک درخواست می‌خوانند.
4. **عملیات سنگین/پس‌زمینه بدون chunk و resume کامل:** قوانین قیمت کانال، همگام‌سازی کمپین، اعمال گروهی قیمت و undo تاریخچه می‌توانند کل داده را در حافظه یک درخواست پردازش کنند.
5. **اتوماسیون در کاتالوگ بیش از ۱۰٬۰۰۰ محصول ناقص می‌ماند و قفل اجرای همزمان ندارد:** محصولات بعد از ۱۰٬۰۰۰ پردازش نمی‌شوند و دو اجرای همزمان می‌توانند اعلان تکراری بفرستند.

**وضعیت تست‌های بازاجرا در همین فاز:**

- `php -l` روی ۵۱ فایل PHP: **۰ خطای سینتکس** (PHP 8.5.13 محلی)
- تست‌های واحد موجود (۵ فایل): **۹۵ بررسی، ۰ شکست** (۷ + ۳۹ + ۵ + ۲۹ + ۱۵)
- تست‌های یکپارچه وردپرس/ووکامرس روی runtime موقت: **۲۶ مجموعه، ۵۴۴ PASS، ۰ FAIL** (WordPress 7.2، WooCommerce 11.3.2، HPOS فعال)
- Browser smoke: اجرای مجدد محلی در این فاز به‌دلیل خطای اتصال مرورگر به سرور موقت (`ERR_CONNECTION_REFUSED`) نتیجه معتبری نداد و شاهد جدید محسوب نمی‌شود؛ آخرین شاهد تاریخی CI برابر **۵۴/۵۴ PASS** بوده است.
- تست‌های زنده تلگرام/بله، SMTP واقعی، پرداخت واقعی، نسخه‌های حداقلی PHP/WP/WC، PHPCS/استاتیک، بار ۱۰٬۰۰۰ رکورد، کرون روی هاست واقعی، چندسایتی و ممیزی مستقل دسترسی‌پذیری در این فاز **انجام نشده‌اند**.

---

## ۲. نقشه مخزن، وابستگی‌ها و اسکریپت‌ها

### ۲.۱ ساختار

- **ریشه مخزن:** ۱۰۴ فایل تحت git، شامل `AGENTS.md`، `README.md`، گزارش‌ها و تصمیم‌های پروژه (`PROJECT_*.md`، `docs/`)، دو بسته قدیمی در `dist/` و افزونه در `omniseller-hub/`.
- **فایل اصلی:** `omniseller-hub/omniseller-hub.php` (۵٬۲۷۳ خط) شامل کلاس `OSH_Plugin`، صفحات مدیریت، handlerها، صف، قیمت‌گذاری، کمپین، گزارش و هوک‌ها.
- **کلاس‌های کمکی:** ۱۷ فایل در `omniseller-hub/includes/`:
  - `class-osh-pricing.php`، `class-osh-db.php`، `class-osh-connectors.php` (شامل قرارداد کانکتور، کانکتور ووکامرس، کانکتور مشترک تلگرام/بله، `OSH_Telegram_Connector`، `OSH_Bale_Connector` و `OSH_Connector_Registry`)، `class-osh-upgrades.php`، `class-osh-inventory.php`، `class-osh-allocations.php`، `class-osh-orders.php`، `class-osh-channel-state.php`، `class-osh-operations.php`، `class-osh-automation.php`، `class-osh-campaigns.php`، `class-osh-batches.php`، `class-osh-utils.php`، `class-osh-reports.php`، `class-osh-tracking.php`، `class-osh-templates.php`، `class-osh-media.php`.
- **اسست‌ها:** `assets/admin.css` (۲۵۵ خط)، `assets/admin.js` (۲۷۸ خط)، `assets/front.css` (فقط استایل نشان کمپین)، چهار وزن فونت محلی Vazirmatn در `assets/fonts/`.
- **uninstall:** `omniseller-hub/uninstall.php` با حذف داده فقط در صورت تنظیم صریح `osh_delete_data_on_uninstall === 'yes'`.
- **مستندات افزونه:** `omniseller-hub/readme.txt` و پوشه `omniseller-hub/docs/` (معماری، محدودیت‌ها، QA، امنیت، تست).
- **تست‌ها:** ۵ فایل unit در `omniseller-hub/tests/test-*.php`، ۲۶ مجموعه integration در `omniseller-hub/tests/integration/` با runner `tests/run-integration.sh`، و smoke مرورگر CDP در `tests/browser/cdp-smoke.mjs`.

### ۲.۲ وابستگی‌ها و پیش‌نیازها

- **وردپرس:** حداقل `6.0` (`omniseller-hub.php:7`)
- **PHP:** حداقل `8.0` (`omniseller-hub.php:8`)
- **WooCommerce:** حداقل `8.0`، تست‌شده تا `11.3` (`omniseller-hub.php:9-10`)
- **سازگاری HPOS:** اعلام‌شده با `before_woocommerce_init` (`omniseller-hub.php:595-600`, `:5267`)
- **Action Scheduler:** در صورت وجود استفاده می‌شود (`as_enqueue_async_action`، `as_schedule_*`، `as_unschedule_*`)؛ fallback وردپرس کرون در `scheduleJob()` (`omniseller-hub.php:2507-2520`) دیده شده است.
- **کتابخانه‌های خارجی PHP/JS:** وابستگی Composer یا npm برای اجرای افزونه وجود ندارد؛ کلاس‌ها با `require_once` دستی بارگذاری می‌شوند (`omniseller-hub.php:27-43`). Node فقط برای تست مرورگر استفاده می‌شود.
- **دیتابیس:** ۱۸ جدول در اسکیمای اصلی (`omniseller-hub.php:209-426`) و جدول `stock_ledger` در ارتقا (`class-osh-upgrades.php:129`)؛ در مجموع ۱۹ جدول افزونه که `uninstall.php:52-54` آن‌ها را حذف می‌کند. `OSH_Upgrades` نسخه اسکیما را با قفل `GET_LOCK` و checkpoint مرحله‌ای مدیریت می‌کند (`class-osh-upgrades.php:9-64`).

### ۲.۳ اسکریپت‌ها و CI

- **workflow:** `.github/workflows/tests.yml`
  - job `unit`: PHP lint + همه `tests/test-*.php` روی матрица PHP `8.1` و `8.3`
  - job `integration`: MySQL 8، نصب WordPress + WooCommerce + فعال‌سازی HPOS، اجرای ۲۶ مجموعه integration، ساخت ۲۵ محصول نمونه و اجرای browser smoke با Chromium روی CDP
- **اسکریپت‌های محلی موجود:** `omniseller-hub/tests/run-integration.sh` و `omniseller-hub/tests/browser/cdp-smoke.mjs`
- **اسکریپت build/release:** در مخزن وجود ندارد؛ فایل‌های `dist/omniseller-hub-1.10.0.zip` و `dist/omniseller-hub-1.11.0.zip` دستی/خارج از مخزن ساخته شده‌اند.
- **نکته بسته‌بندی:** `dist/omniseller-hub-1.11.0.zip` حاوی نسخه `1.11.0` است (`omniseller-hub/omniseller-hub.php` داخل ZIP)، در حالی که هدر مخزن `1.11.1` است؛ ZIP فعلی با HEAD همگام نیست.

---

## ۳. نقشه مسیرهای بک‌اند، کرون و فرانت

### ۳.۱ مسیرهای مدیریت (صفحات)

منو در `omniseller-hub.php:770-792` ثبت می‌شود و همه صفحات با capability `manage_woocommerce` محافظت می‌شوند (`OSH_Plugin::CAP` در `:47`):

| صفحه/اسلاگ | نوع | Handler | خط |
|---|---|---|---|
| `omniseller-hub` (`osh-dashboard`) | منوی اصلی | `pageDashboard` | `770-773`, `:864` |
| `osh-pricing` | منوی اصلی «محصولات» | `pagePricing` | `774`, `:1010` |
| `osh-orders` | منوی اصلی «سفارش‌ها» | `pageOrders` | `775`, `:1830` |
| `osh-channels` | منوی اصلی «کانال‌ها» | `pageChannels` | `776`, `:2039` |
| `osh-reports` | منوی اصلی «گزارش‌ها» | `pageReports` | `777`, `:4500` |
| `osh-settings` | منوی اصلی «تنظیمات» | `pageSettings` | `778`, `:970` |
| `osh-inventory` | زیرمنوی مخفی | `pageInventory` | `780`, `:1506` |
| `osh-campaigns` | زیرمنوی مخفی | `pageCampaigns` | `781`, `:3752` |
| `osh-templates` | زیرمنوی مخفی | `pageTemplates` | `782`, `:2166` |
| `osh-history` | زیرمنوی مخفی | `pageHistory` | `783`, `:4400` |
| `osh-automation` | زیرمنوی مخفی | `pageAutomation` | `784`, `:1936` |
| `osh-sync` | زیرمنوی مخفی | `pageSync` | `785`, `:1611` |
| `osh-guide` | زیرمنوی مخفی | `pageGuide` | `786`, `:2418` |

### ۳.۲ مسیرهای `admin-post.php`

همه handlerهای `admin_post_osh_*` در `omniseller-hub.php:59-130` و `:135` ثبت شده‌اند. همه handlerهای mutating از `self::guard()` استفاده می‌کنند (`check_admin_referer` + `current_user_can('manage_woocommerce')` در `:579-585`)؛ `saveProductMedia` علاوه بر آن `upload_files` را بررسی می‌کند (`:1390`, `:1429`) و `ajaxBatchStatus` nonce و capability را جداگانه بررسی می‌کند (`:3709-3716`).

| حوزه | اکشن‌های `admin_post_osh_*` | محل ثبت | Handlerهای شاخص |
|---|---|---|---|
| اتصال کانال‌ها | `save_telegram`, `test_telegram`, `save_bale`, `test_bale` | `59-62` | `saveMessagingChannel` `:3282`, `testTelegram`/`testBale` `:3315` |
| قیمت و قوانین کانال | `apply_pricing`, `undo_pricing`, `save/delete/apply/preview_channel_rule(s)`, `undo_channel_prices`, `export_price_history` | `63-69`, `75`, `77` | `applyPricing` `:3504`, `applyChannelRules` `:2990`, `exportPriceHistory` `:4789` |
| عملیات گروهی | `batch_action`, `undo_batch`, `batch_retry` | `70-72` | `batchAction` `:3727`, `undoBatchHandler` `:4483` |
| صف/همگام‌سازی | `retry_job`, `reconcile_job`, `sync_repair`, `sync_retry_jobs`, `sync_recover` | `73-74`, `116-118` | `retryJobHandler` `:2653`, `reconcileJobHandler` `:2701`, `syncRepairHandler` `:1778` |
| کمپین‌ها | `save_campaign`, `apply_campaign`, `end_campaign`, `delete_campaign` | `78-81` | `saveCampaign` `:3982`, `applyCampaignHandler` `:4146`, `endCampaignHandler` `:4200` |
| اتوماسیون | `save_automation_schedule`, `save_rule`, `delete_rule`, `toggle_rule`, `run_rules` | `88-93` | `saveRule` `:5042`, `runRules` `:5131` |
| سفارش‌ها | `update_order`, `create_manual_order`, `reconcile_order` | `92`, `106`, `111` | `updateOrder` `:5002`, `createManualOrderHandler` `:4920`, `reconcileOrderHandler` `:4988` |
| موجودی/تخصیص | `sync_inventory`, `adjust_inventory`, `set_allocation`, `delete_allocation` | `112-115` | `syncInventory` `:5247`, `adjustInventory` `:5204` |
| قالب‌ها | `preview/save/delete/duplicate/set_default/restore_template`, `save_template_settings` | `123-129` | `saveTemplateHandler` `:2277`, `previewTemplateHandler` `:2307` |
| رسانه محصول | `save_product_media` | `130` | `saveProductMedia` `:1367` |
| عمومی و انتشار | `save_general`, `publish_telegram`, `publish_bale`, `preview_telegram`, `preview_bale` | `120-122`, `135` | `saveGeneral` `:602`, `publishMessagingChannel` `:3455` |

### ۳.۳ AJAX، هوک‌های Action Scheduler و WP-Cron

- **AJAX:** `wp_ajax_osh_batch_status` (`:119`) → `ajaxBatchStatus` (`:3709-3716`)؛ فقط برای کاربران دارای capability و nonce معتبر.
- **هوک‌های Action Scheduler/Cron ثبت‌شده:**
  - `osh_process_batch` (`:76`) → `OSH_Batches::process`
  - `osh_campaign_start` (`:82`) → `campaignStart`
  - `osh_campaign_end` (`:83`) → `campaignEnd`
  - `osh_run_automation` (`:94`) → `OSH_Automation::run`
  - `osh_campaign_catchup` (`:132`) → `campaignCron`، زمان‌بندی تکراری در `ensureCatchupSchedule` (`:4121-4129`)
  - `osh_process_job` (`:137`) → `processJob`
  - `admin_init` catch-up و recover: `:131-134`
  - `init` capture ردیابی منبع و init افزونه/زمان‌بندی catch-up: `:5270-5273`
- **صف:** `enqueue()` (`:2467-2505`) job را در جدول `osh_jobs` می‌نویسد و با Action Scheduler یا فراخوانی مستقیم (`:2499-2503`) اجرا می‌کند؛ `processJob()` claim اتمیک با `UPDATE ... status='running'` و قفل کانال با `GET_LOCK` دارد (`:2531-2561`)؛ `recoverJobs()` پس از ۹۰۰ ثانیه jobهای گیرکرده را `unknown` می‌کند (`:2713-2728`).

### ۳.۴ مسیرهای فرانت و هوک‌های ووکامرس

- **ردیابی منبع:** `OSH_Tracking::capture` روی `init` (`:5270`) پارامترهای `osh_channel` و `osh_campaign` را در نشست/کوکی first-party ذخیره می‌کند (`includes/class-osh-tracking.php:60-80`, `:131-149`).
- **سفارش و منبع:** `tagCheckout` روی `woocommerce_checkout_create_order` (`:102`) و `attributeOrder` روی سه هوک پردازش سفارش (`:103-105`).
- **موجودی/سفارش:** هوک‌های تغییر موجودی محصول/متغیر (`:95-96`)، کاهش/تکمیل موجودی سفارش (`:97-98`), لغو/شکست/بازگردانی (`:99-101`), refund (`:110`)، reconcile (`:111`).
- **انتشار/همگام‌سازی:** `queueChannelSync` روی `woocommerce_update_product` و `woocommerce_update_product_variation` (`:107-108`)؛ `forgetProductOperations` روی `before_delete_post` (`:109`) و enqueue حذف پیام در `:3357-3364`.
- **کمپین:** نشان کمپین روی حلقه فروشگاه و صفحه محصول (`:84-85`), اسست فرانت `frontAssets` (`:86`, `:4384-4389`), فیلتر قیمت حراج `campaignSalePrice` (`:87`, `:4390-4396`).
- **HPOS:** اعلام سازگاری در `before_woocommerce_init` (`:5267`, `:595-600`).

---

## ۴. تاریخچه گیت

### ۴.۱ وضعیت شاخه‌ها

- **remote:** `origin` → `https://github.com/mahditak-coder/omniseller-hub.git`
- **شاخه جاری:** `feature/torob-removal-bale-support`
- **HEAD:** `fc4c5e0` (`docs: add AGENTS.md engineering workflow`)
- **`main`:** `3cb15b1` (`feat(ui): 1.3.32 - professional RTL design system, local Vazirmatn, catalog browser`)
- **فاصله main و HEAD:** `main` **۰ کامیت جلوتر** و HEAD **۴۲ کامیت جلوتر** از `main` است (`ahead 42, behind 0`). یعنی کد تست‌شده روی `main` نیست و انتشار از `main` نسخه قدیمی 1.3.32 را می‌دهد.
- **فاصله با remote شاخه جاری:** شاخه جاری **۲ کامیت** جلوتر از `origin/feature/torob-removal-bale-support` است:
  - `91d80e3` — `feat(ui): remove duplicate sidebar and improve mobile admin layout`
  - `fc4c5e0` — `docs: add AGENTS.md engineering workflow`
- **تگ‌ها:** هیچ تگی وجود ندارد (`git tag` خالی است).
- **شاخه‌ها (وضعیت در زمان ممیزی):** ۱۴ شاخه محلی و ۱۵ مرجع remote (شامل `origin/HEAD`)؛ شاخه‌های تاریخی `phase-0-audit` تا `phase-7b`، `completion/production-readiness-2026-12-16`، `remediation/rc-audit-2026-12-15` و `feature/test-infrastructure` در آن زمان در `main` ادغام نشده بودند و نقاط جدا از main داشتند.
- **به‌روزرسانی فاز ۱:** `main` به‌صورت fast-forward با آخرین کد همگام شد، شاخه‌های ادغام‌شده محلی حذف شدند و تگ `v1.11.1` ساخته شد؛ جزئیات و شواهد تست در `PHASE-1-REPORT.md` ثبت شده است.
- **تعداد کامیت‌های unmerged نسبت به main:** ۴۲ کامیت (فهرست کامل زیر). هیچ کامیت `main`-only وجود ندارد، پس از نظر گرافیکی fast-forward ممکن است، اما تصمیم ادغام/rebase باید در فاز ۱ گرفته شود.

```text
fc4c5e0 docs: add AGENTS.md engineering workflow
91d80e3 feat(ui): remove duplicate sidebar and improve mobile admin layout
9f9cc84 docs: record media management CI run and package checksum
d27f88d feat: manage product photo/video and fix Telegram SVG publish
1af0177 docs: record UX simplification CI run and package checksum
0241d81 feat: simplify admin UX and remove market pricing/currency conversion
2d0d4f0 docs: record 1.11.0 smoke on the 150-product QA store
4104b47 docs: note docs-commit CI run for 1.11.0
52dc837 docs: record 1.11.0 CI run 49727386267
dad3c16 docs: record 1.11.0 implementation, evidence and open gates
a8efbf9 test: cover templates, attribution, readiness and the 1.11.0 lifecycle
67ae60a feat: publication templates, publish readiness and source attribution
f10a753 docs: record 1.10.0 CI and verification evidence
783bc40 feat: remove retired channel and ship full Bale support
0418209 docs(completion): record final HEAD CI run and direct download status
461257e docs(completion): record CI pass and finalize 1.9.0 package metadata
b58e87f fix(completion): harden validation and handlers, verify HPOS legacy, package 1.9.0
4413198 chore(completion): add persistent project control ledger
329b702 docs(remediation): record RC audit remediation, test evidence and open release gates
aa52447 fix(queries): paginate reconcile, campaign targets and admin catalog queries
09e63a2 fix(lifecycle): clean plugin schedules and transients on deactivation and opt-in uninstall
78180bb fix(export): neutralize spreadsheet formulas in price-history CSV cells
02e4cfe fix(telegram): store credential-fingerprint verification and redact tokens in all connector errors
dad24c2 fix(utils): format Jalali dates in the WordPress site timezone
cc40537 fix(campaigns): preserve non-campaign channel ownership by default with explicit overwrite policy
0fd1262 fix(torob): deprecate and gate legacy feed per ADR-010 while preserving data
c470863 fix(automation): replace destructive block_channel with soft-block state and alert cooldown
4ff694c fix(campaigns): serialize apply/end with resumable journal and lifecycle guards
c70bf08 docs(phase7b): record reporting, campaign and notification behavior, tests and CI run 49595221487
07e4ef2 feat(phase7b): WooCommerce sales reporting, campaign lifecycle visibility and truthful notification states
0e30b03 docs(phase7a): record successful CI run for e22f7ab
e22f7ab feat(phase7a): safety & readiness for ambiguous delivery, channel pricing ownership and real notifications (1.9.0)
2f0bcb9 feat(phase6): product workspace, cross-page selection and variation campaign coverage (1.8.0)
8ab4090 feat(phase5): catalog filters, selection-scoped price batches and channel pricing precedence (1.7.0)
791dac1 feat(phase4): telegram message sync, dedupe and connector capability matrix (1.6.0)
c57688e feat(phase3): unified operation center, correlation/actor and unknown reconciliation (1.5.0)
08c6ef3 feat(phase2): canonical manual orders, source attribution and channel product state (1.4.0)
d39a507 fix(phase1): timezone-aware campaign scheduling, market idempotency, price precedence and direct-price semantics
0293e6a docs: Phase 0 audit report, project status and master architecture plan
d289d56 test(queue): handle a channel with null settings in CI
e315a27 fix(ui,ci): force plugin RTL on non-RTL sites and harden CI setup
45fe8d0 test: add repeatable WordPress integration suite, CI workflow and testing docs
```

### ۴.۲ نکته بسته‌بندی

- `dist/omniseller-hub-1.10.0.zip` و `dist/omniseller-hub-1.11.0.zip` هر دو در مخزن هستند؛ ZIP 1.11.0 داخل خودش `Version: 1.11.0` دارد، در حالی که HEAD هدر `1.11.1` دارد. این بسته با کد فعلی همگام نیست و باید در فاز ۱۰ (و پس از همگام‌سازی main در فاز ۱) از روی commit تگ‌خورده بازسازی شود.

---

## ۵. فهرست مشکلات

راهنمای اولویت‌ها: **P0** مانع فروش/عملیات اصلی، **P1** باید قبل از انتشار رفع شود، **P2** بهبود کیفیت.

### P0 — موانع فروش

| شناسه | مکان (فایل:خط) | توضیح یک‌خطی | راه‌حل پیشنهادی |
|---|---|---|---|
| **P0-1** | `omniseller-hub/omniseller-hub.php:2550-2563`، `:3357-3364`؛ `includes/class-osh-connectors.php:99`, `:295-303`, `:450-467` | حذف محصول job `unpublish_product` را می‌سازد، اما `processJob()` فقط `publish_product` و `sync_product` را مجاز می‌داند؛ بنابراین نتیجه «اقدام ناشناخته» و وضعیت `failed` است و `deleteMessage` هرگز صدا زده نمی‌شود و پیام منتشرشده در تلگرام/بله باقی می‌ماند. | در `processJob()` اکشن `unpublish_product` را با بررسی capability `unpublish_product` و بدون بررسی آمادگی انتشار مجاز کن؛ payload شامل `remote_id` را به `deliver()` بده و حالت `unpublished` و پاک‌سازی وضعیت/شناسه را idempotent کن. تست موفق، خطای API، عدم دسترسی و حذف تکراری اضافه شود (فاز ۲). |
| **P0-2** | `omniseller-hub/omniseller-hub.php:2467-2504`؛ اسکیمای جدول jobs: `omniseller-hub.php:229-245` (خط ۲۴۴ فقط `KEY dedupe_key`) | `enqueue()` برای جلوگیری از تکرار ابتدا `SELECT` و سپس `INSERT` می‌زند و دیتابیس قید یکتایی روی job فعال ندارد؛ دو درخواست همزمان می‌توانند jobهای `pending/running` تکراری برای یک محصول/کانال بسازند. | قید یکتای واقعی برای jobهای فعال اضافه کن (مثلاً کلید فعال/ستون کمکی یکتا یا تراکنش + قفل ردیف با بازبینی مجدد) و درج را به `INSERT ... ON DUPLICATE KEY`/`INSERT IGNORE` تبدیل کن؛ پردازش را کاملاً idempotent کن و تست همزمانی دو worker بنویس (فاز ۳). |
| **P0-3** | `omniseller-hub/omniseller-hub.php:1519`، `:1847`، `:2085`، `:2178`، `:3761`، `:3762`، `:3793`، `:3428-3434` | پنج صفحه مدیریت (`pageInventory`, `pageOrders`, `pageChannels`, `pageTemplates`, `pageCampaigns`) با `wc_get_products(['limit' => -1])` کل کاتالوگ را در هر بازدید می‌خوانند؛ `queueCampaignChannelSync` هم محصولات دسته را با `get_posts(['numberposts' => -1])` کامل بارگذاری می‌کند و صفحه کمپین‌ها همه کمپین‌ها/شمارش‌ها را بدون صفحه‌بندی می‌خواند؛ در فروشگاه بزرگ خطر timeout/OOM و کندی شدید وجود دارد. | همه انتخابگرها/لیست‌ها را به جست‌وجوی صفحه‌بندی‌شده یا AJAX/Select2 با cursor/offset و سقف صریح تبدیل کن؛ برای `queueCampaignChannelSync` پردازش صفحه‌ای/صفی با cursor انجام بده و تست `test-remediation-queries.php:13` را با رفتار جدید همگام کن (فاز ۴ و ۸). |
| **P0-4** | `omniseller-hub/omniseller-hub.php:2990-3104` (فراخوانی همزمان در `:4876-4880`)، `:3149-3175`، `:3414-3443`، `:3592-3659`، `:5176-5201`؛ `includes/class-osh-campaigns.php:713` | `applyChannelRules`، `queueCampaignChannelSync`، `applyPriceBatch` و undoها کل رکوردها/تاریخچه را در حافظه یک درخواست جمع می‌کنند و بدون chunk، checkpoint یا resume اجرا می‌شوند؛ در کاتالوگ بزرگ درخواست مدیریتی می‌تواند قطع شود یا ناقص بماند و `queueCampaignChannelSync` در حین قفل کمپین اجرا می‌شود. | پردازش را به job/chunk در Action Scheduler با cursor، checkpoint، retry/backoff و امکان resume منتقل کن؛ برای پیش‌نمایش فقط تعداد محدودی ردیف نگه دار و صفحه‌بندی کن؛ حافظه را به اندازه یک chunk محدود کن و تست ۱۰٬۰۰۰ رکورد اضافه کن (فاز ۴). |
| **P0-5** | `includes/class-osh-automation.php:16-17`، `:139-345` (به‌ویژه `:180-182`، `:247-261`، `:291-293`، `:306-314`) | `OSH_Automation::run()` حداکثر ۱۰۰ صفحه × ۱۰۰ محصول یعنی ۱۰٬۰۰۰ محصول را می‌پیماید و فراتر از آن را `truncated` می‌کند؛ در حالت truncation آزادسازی بلوک‌ها را هم رد می‌کند (`:306`)؛ همچنین هیچ قفل اجرای همزمانی ندارد و دو اجرای موازی می‌توانند قبل از ثبت cooldown ایمیل تکراری بفرستند و برای هر محصول `wp_mail` و audit جداگانه بزنند. | یک قفل advisory با TTL اضافه کن، پردازش را بر اساس cursor/صف صفحه‌ای تا پایان کاتالوگ ادامه بده (بدون بریدن ۱۰٬۰۰۰)، اعلان‌ها را batch/queue کن و در صورت ناتمام ماندن وضعیت را صریح و قابل resume نگه دار؛ تست همزمانی و کاتالوگ بزرگ بنویس (فاز ۳ و ۴). |

### P1 — باید قبل از انتشار رفع شود

| شناسه | مکان (فایل:خط) | توضیح یک‌خطی | راه‌حل پیشنهادی |
|---|---|---|---|
| **P1-1** | `omniseller-hub/omniseller-hub.php:3815`، `:3863`، `:3919-3928` | فرم ویزارد کمپین در خط ۳۸۱۵ باز می‌شود اما قبل از بستن `</section>` در خط ۳۸۶۳ بسته نمی‌شود؛ در نتیجه فرم‌های عملیات هر ردیف کمپین (`اعمال`، `پایان`، `لغو`، `حذف`) درون آن تودرتو می‌شوند، HTML نامعتبر تولید می‌شود و احتمال ارسال اشتباه فرم/nonce وجود دارد. | قبل از `</section>` خط ۳۸۶۳ تگ `</form>` را ببند و فرم‌های ردیف‌ها را مستقل نگه دار؛ یک تست HTML/مرورگر برای ساختار فرم و ارسال صحیح هر اکشن اضافه کن (فاز ۹). |
| **P1-2** | `omniseller-hub/omniseller-hub.php:4239-4284`، `:4137-4143`؛ `includes/class-osh-campaigns.php:403-418`, `:726-741` | `catchUpCampaigns()` برای due/blocked/expired فقط `LIMIT 3` می‌گیرد و خودش قفل سراسری ندارد (هرچند `apply/end` قفل داخلی دارند)؛ اگر بیش از سه کمپین همزمان سررسید شوند، اعمال/پایان آن‌ها بین اجراهای بعدی عقب می‌افتد و اجراهای همزمان admin_init/cron می‌توانند کار تکراری/audit تکراری ایجاد کنند. | catch-up را داخل یک قفل سراسری و حلقه صفحه‌ای با cursor/LIMIT بیشتر اجرا کن و شکست هر کمپین را بدون توقف بقیه ثبت کن؛ تست چند کمپین همزمان و اجرای موازی اضافه شود. |
| **P1-3** | وضعیت git: `main` در `3cb15b1`، HEAD در `fc4c5e0` (`ahead 42, behind 0`)، بدون تگ؛ شاخه‌های `phase-*`/`completion`/`remediation` ادغام‌نشده | کد تست‌شده روی `main` نیست (main هنوز 1.3.32 است)، هیچ تگ نسخه‌ای وجود ندارد و ۱۴ شاخه محلی/۱۵ مرجع remote پراکنده‌اند؛ انتشار از main نسخه قدیمی را تحویل می‌دهد. | در فاز ۱ `main` را با آخرین کد صحیح همگام کن (fast-forward/rebase تمیز بدون حذف کامیت)، شاخه‌های مرده را پس از بررسی حذف کن، تگ semver بزن و تضمین کن CI روی همان main اجرا می‌شود. |
| **P1-4** | `dist/omniseller-hub-1.11.0.zip` (داخل ZIP: `Version: 1.11.0`)، `dist/omniseller-hub-1.10.0.zip`؛ نبود اسکریپت build/release؛ `omniseller-hub/readme.txt` | بسته توزیع فعلی با هدر `1.11.1` همگام نیست و اسکریپت خودکار ساخت/انتشار وجود ندارد؛ خطر تحویل بسته قدیمی یا ناسازگار به مشتری وجود دارد. | اسکریپت build تکرارپذیر (حذف فایل‌های غیرلازم/تست‌ها، بررسی نسخه‌ها، checksum) و release workflow اضافه کن؛ ZIP 1.11.x را از روی commit تگ‌خورده بازسازی و بسته‌های قدیمی را از `dist/` پاک/آرشیو کن (فاز ۱۰). |
| **P1-5** | `.github/workflows/tests.yml:23`, `:61`؛ `omniseller-hub/tests/`؛ نبود PHPCS/PHPStan/Composer | تست‌ها اسکریپت‌های سفارشی هستند نه PHPUnit + WP test suite؛ CI فقط PHP 8.1/8.3 و آخرین WP/WC را تست می‌کند و حداقل‌های اعلام‌شده PHP 8.0، WP 6.0 و WC 8.0، static analysis و PHPCS را پوشش نمی‌دهد. | ساختار تست را در فاز ۵ به PHPUnit/WP test suite استاندارد کن (تست‌های موجود را حفظ/مهاجرت بده)، PHPCS/WPCS و تحلیل استاتیک، build check و یک job سازگاری با حداقل نسخه‌ها به CI اضافه کن. |
| **P1-6** | `omniseller-hub/omniseller-hub.php:14-15`؛ نبود `omniseller-hub/languages/`؛ `omniseller-hub/assets/admin.js`؛ ۰ فراخوانی `__()`/`_e()`/`esc_html__` در ۵۱ فایل PHP | با وجود اعلام `Text Domain: omniseller-hub` و `Domain Path: /languages`، هیچ رشته‌ای از توابع ترجمه استفاده نمی‌کند، پوشه languages و فایل `.pot` وجود ندارد و رشته‌های فارسی در PHP/JS هاردکد شده‌اند؛ استاندارد بسته‌بندی وردپرس و ترجمه‌پذیری برقرار نیست. | در فاز ۱۰ همه رشته‌های قابل ترجمه PHP/JS را به توابع i18n با domain مشخص منتقل کن، `load_plugin_textdomain` و `.pot` بساز و متن‌های JS را با `wp_localize_script`/`wp_set_script_translations` تأمین کن؛ UI فارسی فعلی حفظ شود. |

### P2 — بهبود

| شناسه | مکان (فایل:خط) | توضیح یک‌خطی | راه‌حل پیشنهادی |
|---|---|---|---|
| **P2-1** | `omniseller-hub/omniseller-hub.php:1038`, `:1748`, `:1760`, `:2443`, `:4665`؛ `assets/admin.css:44`, `:70-71`, `:199-215` | استایل‌های inline (عرض/ارتفاع progress و بار نمودار)، `onclick="return confirm(...)"` و یک بلوک `<script>` در PHP وجود دارد؛ `admin.css` هیچ پشتیبانی `prefers-color-scheme` (دارک‌مود) ندارد و `:focus-visible` فقط برای دو عنصر تعریف شده است. | در فاز ۹ استایل‌ها/اسکریپت‌ها را به assetهای نسخه‌دار منتقل کن، CSS variables و تم روشن/تاریک اضافه کن، حالت‌های خالی/لودینگ/خطا را یکدست کن و ممیزی WCAG AA/کیبورد/کنتراست انجام بده. |
| **P2-2** | `omniseller-hub/uninstall.php:52-66` | uninstall فقط جدول‌ها/گزینه‌ها/متای سایت جاری را با `$wpdb->prefix` پاک می‌کند؛ در چندسایتی با فعال‌سازی شبکه‌ای داده سایت‌های دیگر باقی می‌ماند و حلقه `get_sites()` دیده نمی‌شود. | یا پشتیبانی multisite با پیمایش سایت‌ها در uninstall اضافه شود یا فعال‌سازی شبکه‌ای به‌صراحت مستند/مسدود شود و تست آن نوشته شود (فاز ۶/۷). |
| **P2-3** | `omniseller-hub.php:3386-3407` (`queueChannelSync` برای هر کانال)، `:3021-3024` و `:3611-3612` (بارگذاری تک‌تک variationها)، `:3785-3788` (variationهای کمپین)، `:3388` | مسیر ذخیره محصول و برخی صفحات مدیریت برای هر محصول/کانال `wc_get_product` و کوئری جدا می‌زنند (N+1) و کش/prime مناسب ندارند؛ در کاتالوگ بزرگ هزینه کوئری بالا می‌رود. | در فاز ۸ واکشی variationها را batch/prime کن، نتیجه قواعد را کش کن، کوئری‌های تکراری صفحه‌ها را حذف یا cache کن و قبل/بعد تعداد کوئری و زمان پاسخ را در `PERFORMANCE.md` ثبت کن. |
| **P2-4** | `omniseller-hub/docs/` داخل بسته ZIP؛ نبود `LICENSE` در ریشه/بسته؛ `README.md` و `PROJECT_*.md` ریشه | بسته فعلی مستندات داخلی/گزارش‌های قدیمی را همراه خود دارد و فایل مجوز مستقل `LICENSE` در بسته دیده نمی‌شود؛ ساختار مستندات کاربر/توسعه‌دهنده برای محصول تجاری یکدست نیست. | در فاز ۱۰ بسته نهایی را تمیز کن (فقط فایل‌های لازم اجرا + `readme.txt` + `LICENSE` + مستندات کاربر)، `LICENSE`/`CHANGELOG` استاندارد اضافه کن و `README` نصب/پیکربندی/عیب‌یابی/FAQ را کامل کن. |

---

## ۶. شواهد تست و موارد تست‌نشده

### ۶.۱ نتایج بازاجرا در فاز ۰

| بررسی | دستور/محیط | نتیجه |
|---|---|---|
| PHP lint | `find omniseller-hub -name '*.php' -print0 \| xargs -0 -n1 php -l` روی ۵۱ فایل، PHP 8.5.13 | **PASS — ۰ خطا** |
| Unit tests | ۵ فایل `omniseller-hub/tests/test-*.php` | **PASS — ۹۵ بررسی، ۰ شکست** (`automation: 7`, `pricing: 39`, `release: 5`, `reports: 29`, `utils: 15`) |
| Integration tests | `OSH_TEST_WP_PATH=.../runtime/ci-repro OSH_TEST_ALLOW_WRITE=1 bash omniseller-hub/tests/run-integration.sh`، WordPress 7.2، WooCommerce 11.3.2، HPOS فعال، MariaDB موقت روی 127.0.0.1:3307 | **PASS — ۲۶ مجموعه، ۵۴۴ PASS، ۰ FAIL**؛ هشدارهای `sendmail` محیط موقت در مجموعه orders طبیعی است و شکست تست نیست. |
| Browser smoke (CDP) | تلاش محلی روی runtime موقت؛ سپس خطای اتصال مرورگر `ERR_CONNECTION_REFUSED` | **نامعتبر/NOT TESTED در این فاز**؛ به‌دلیل خطای هارنس محلی نمی‌توان آن را شاهد قبولی یا شکست محصول دانست. شاهد تاریخی CI قبلی: ۵۴/۵۴ PASS. |

### ۶.۲ موارد بررسی‌شده و سالم از نظر ساختاری (نه تأیید امنیتی نهایی)

- همه handlerهای `admin_post_osh_*` و AJAX guard دارند؛ `saveProductMedia` مجوز `upload_files` را جدا بررسی می‌کند (`:1390`, `:1429`).
- `OSH_Connectors` توکن را در پیام‌های خطا redact می‌کند (`class-osh-connectors.php:290`) و `classify` خطاهای مبهم/۵xx را به‌صورت محافظه‌کارانه مدیریت می‌کند (`:473+`).
- موجودی مرکزی رزرو/آزادسازی تراکنشی با `FOR UPDATE` دارد (`class-osh-inventory.php:19-227`)؛ `syncAll` صفحه‌بندی‌شده با سقف ۱۰۰۰ صفحه است (`:334-360`).
- گزارش‌های فروش/کمپین/اعلان محدود و read-only هستند (`class-osh-reports.php:121-360`, `:448+`).
- CSV خروجی قیمت، سلول‌ها را با `csvSafeCell` neutralize می‌کند (`omniseller-hub.php:4747-4766`) و خروجی محدود به ۵۰٬۰۰۰ ردیف است (`:4779`).
- `uninstall.php` به‌صورت پیش‌فرض داده را نگه می‌دارد و فقط با opt-in صریح حذف می‌کند (`:14-16`).
- ردیابی منبع first-party است و منبع نامشخص را خالی نگه می‌دارد (`class-osh-tracking.php:60-80`, `:111-129`).

### ۶.۳ تست‌ها/بررسی‌های انجام‌نشده یا مسدود

- تحویل زنده تلگرام/بله با توکن واقعی: **BLOCKED / NOT TESTED** (توکن واقعی و مجوز ارسال زنده در دسترس/مجاز نبود؛ فقط mock تست شده است).
- SMTP واقعی و تحویل ایمیل به صندوق ورودی: **NOT TESTED** (فقط نتیجه `wp_mail` / transport acceptance در تست‌ها بررسی می‌شود).
- پرداخت واقعی، درگاه بانکی و checkout زنده: **NOT TESTED**.
- حداقل نسخه‌ها: PHP 8.0، WordPress 6.0، WooCommerce 8.0: **NOT TESTED** (اجراهای محلی روی PHP 8.5.13 و WP 7.2/WC 11.3.2 بوده؛ CI فعلی 8.1/8.3).
- PHPCS/WPCS، تحلیل استاتیک، ممیزی مستقل امنیت/نفوذ، تست بار ۱۰٬۰۰۰ رکورد، کرون روی هاست واقعی، ارتقای HPOS↔Legacy و چندسایتی: **NOT TESTED/BLOCKED**.
- تست دسترسی‌پذیری مستقل و مرورگرهای غیر Chromium: **NOT TESTED**.
- Browser smoke محلی در این فاز: **NOT TESTED/INVALID** به‌دلیل خطای اتصال هارنس؛ شاهد تاریخی CI جایگزین شاهد تازه نیست.

---

## ۷. جمع‌بندی و گام بعدی

- **تعداد یافته‌ها:** ۵ مورد P0، ۶ مورد P1، ۴ مورد P2.
- **مانع اصلی فروش:** باگ حذف پیام (P0-1)، race صف (P0-2)، بارگذاری‌های بی‌سقف/ عملیات سنگین (P0-3 تا P0-5) و سپس همگام‌سازی main/بسته‌بندی/تست‌ها/i18n (P1).
- **تغییرات این فاز:** فقط ایجاد `AUDIT.md`؛ هیچ فایل افزونه، تست، تنظیمات سرور یا remote تغییر نکرد و هیچ push/deploy انجام نشد.
- **گام بعدی:** اجرای فاز ۱ فقط پس از دستور صریح مالک با عبارت «فاز ۱ را اجرا کن و در پایان گزارش بده».
