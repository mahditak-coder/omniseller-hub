# گزارش فاز ۴ — پردازش پس‌زمینه قابل ازسرگیری، صفحه‌بندی محدود و تست مقیاس ۱۰٬۰۰۰ رکورد

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.12.0` (مهاجرت `1.12.0 => taskQueue` برای جدول‌های `tasks` و `notifications`)
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، ارسال واقعی به کانال/ایمیل یا تغییر تنظیمات سرور.
- **کامیت‌های فاز:** `4f840ef` (کد و اسکیما)، `a1c6174` (تست‌ها و سخت‌سازی worker تست) + کامیت گزارش.

## ۱. مشکلات هدف (P0-3، P0-4، P0-5 و P1-2)

| مورد | مشکل قبلی | وضعیت این فاز |
|---|---|---|
| **P0-3** انتخابگرها و فهرست‌های مدیریت | پنج صفحه مدیریت با `wc_get_products(['limit' => -1])` کل کاتالوگ را در هر بازدید می‌خواندند؛ `queueCampaignChannelSync` محصولات دسته را با `numberposts => -1` بارگذاری می‌کرد و صفحه کمپین‌ها بدون صفحه‌بندی همه کمپین‌ها/شمارش‌ها را می‌خواند. | رفع شد: انتخابگرها فقط یک صفحه محدود (پیش‌فرض ۱۰۰، فیلتر `osh_admin_picker_limit`) می‌خوانند، انتخاب‌های ذخیره‌شده صریحاً اضافه می‌شوند و جست‌وجوی AJAX با nonce و بررسی دسترسی اضافه شد؛ فهرست کمپین‌ها صفحه‌بندی و ورودی‌های فعال/تقویم/تداخل محدود شدند؛ `queueCampaignChannelSync` به تسک صفحه‌ای `campaign_sync` تبدیل شد. |
| **P0-4** پردازش‌های بلند بدون chunk/resume | `applyChannelRules`، `applyPriceBatch`، `undoChannelBatch`، بازگردانی دسته، همگام‌سازی کمپین و اعمال/پایان کمپین رکوردها و تاریخچه را در یک درخواست و در حافظه جمع می‌کردند و در کاتالوگ بزرگ با timeout/قطع درخواست ناقص می‌ماندند. | رفع شد: صف تسک پایدار با کرسر ذخیره‌شده (`cursor_pos`)، پردازش مرحله‌ای با سقف هر chunk، ادامه خودکار با Action Scheduler و drain درون‌درخواستی با بودجه زمانی؛ اعمال/پایان کمپین و preview با keyset page؛ بازیابی تسک‌های کهنه و batchهای نیمه‌کاره. |
| **P0-5** سقف ۱۰٬۰۰۰ محصول در automation | `OSH_Automation` محصولات را تا سقف ۱۰٬۰۰۰ می‌خواند و اعلان‌ها را در همان درخواست/حافظه پردازش می‌کرد؛ اجرای همزمان هم صف/قفل نداشت. | رفع شد: اسکن و آزادسازی بلوک‌ها مرحله‌ای (`scan` → `release` → `done`) با keyset cursor، حذف سقف ۱۰٬۰۰۰، جدول `notifications` با dedupe فعال، cooldown و retry/backoff؛ قفل فاز ۳ حفظ شد. |
| **P1-2** catch-up کمپین‌ها | پیمایش سررسیدها با `LIMIT` ثابت می‌توانست کمپین‌ها را جا بیندازد، خطای یک کمپین کل چرخه را متوقف می‌کرد و قفل سراسری نداشت. | رفع شد: قفل advisory `campaign_catchup`، پیمایش keyset در صفحه‌های محدود با فیلترهای `osh_campaign_catchup_page_size/max_pages/budget`، جداسازی خطای هر کمپین با audit و ادامه بقیه. |

## ۲. تغییرات کد

### الف) صف تسک پایدار و اسکیما (`includes/class-osh-tasks.php`، `omniseller-hub.php`، `includes/class-osh-upgrades.php`، `uninstall.php`، `readme.txt`)

- دو جدول جدید اضافه شد:
  - `tasks`: شناسه متنی `tk_...`، نوع، وضعیت (`pending/running/done/failed/cancelled`)، `cursor_pos`، `payload` JSON (شامل state انباشته)، شمارنده‌های `processed/success/failed`، `attempts`، `next_attempt_at`، خطا و زمان‌ها.
  - `notifications`: اعلان‌های صف‌شده با `rule_id/product_id/channel_key/recipient`، وضعیت، تلاش‌ها، `next_attempt_at` و کلید یکتای فعال برای جلوگیری از ارسال تکراری.
- `OSH_Upgrades::VERSION` به `1.12.0` رسید و گام `taskQueue` ستون‌ها/ایندکس‌های دو جدول را بررسی/نصب می‌کند. نسخه افزونه، هدر، `OSH_VERSION`، `readme.txt` (Stable tag و changelog) و `uninstall.php` (حذف جدول‌ها و پاک‌سازی هوک‌های Action Scheduler اضافه‌شده) هم‌راستا شدند.
- `OSH_Tasks` این چرخه را فراهم می‌کند:
  - `enqueue()` ایجاد تسک + زمان‌بندی `osh_process_task`؛ `schedule()` برای ادامه تکراری action نمی‌سازد؛ `cancel()` ادامه را لغو می‌کند.
  - `claim()` اتمی با `UPDATE ... WHERE` و تشخیص تسک `running` کهنه (۹۰۰ ثانیه)؛ `recover()` تسک‌های گیرکرده را `pending` و دوباره زمان‌بندی می‌کند.
  - `process()` دقیقاً یک chunk محدود (حداکثر ۵۰۰) اجرا می‌کند، `cursor_pos` و شمارنده‌ها/state را **قبل از** زمان‌بندی chunk بعد ذخیره می‌کند؛ retry با backoff `[30, 120, 300, 900, 1800]` (قابل فیلتر) و سقف تلاش دارد و پس از پایان، action را حذف می‌کند.
  - `drain()` چند chunk را در همان درخواست تا سقف مرحله/بودجه زمانی (پیش‌فرض ۲۰ ثانیه، فیلتر `osh_task_request_budget`) اجرا می‌کند تا درخواست‌های کوچک همگام بمانند و کار بزرگ با Action Scheduler ادامه یابد.
- `OSH_Plugin::runTask()` انواع `channel_rules`، `undo_channel`، `undo_price`، `campaign_sync`، `automation_rule` و صف اعلان را به chunkهای محدود مسیردهی می‌کند.
- `OSH_Batches` برای بازیابی batchهای گیرکرده/کهنه و ذخیره امن وضعیت تکمیل شد؛ APIهای عمومی قبلی (`applyChannelRules`، `applyPriceBatch`، `undoChannelBatch`، `undoPriceBatch`، `queueCampaignChannelSync`) به تسک پایدار تبدیل شدند و برای درخواست‌های کوچک/تست‌ها تا پایان drain می‌شوند.

### ب) صفحه‌بندی اعمال/پایان کمپین و preview (`includes/class-osh-campaigns.php`)

- `apply()`/`end()` زیر قفل کمپین با صفحه‌های keyset کار می‌کنند:
  - `chunkTargetProductIds()` محصولات هدف را صفحه‌به‌صفحه با join روی دسته/وضعیت انتشار و انتخاب‌های صریح برمی‌گرداند؛ `expandTargetKeys()` فقط همین صفحه را بسط می‌دهد.
  - شمارش‌های تاریخچه/مالکیت/override و `already_applied`/`ownership_skips`/`resumable` حفظ شدند؛ پایان کمپین idempotent است.
- `preview()` به‌جای بارگذاری کل هدف‌ها، صفحه‌های محدود را جریان می‌دهد (فیلتر `osh_campaign_preview_page_size`) و فقط تا `limit` خروجی نگه می‌دارد؛ انتخاب‌های خارج از دسته هم فیلتر می‌شوند.

### ج) هوک‌های مدیریتی و انتخابگرها (`omniseller-hub.php`، `assets/admin.js`)

- `pickerProducts()` حداکثر یک صفحه ۱۰۰تایی با `'paginate' => true` می‌خواند؛ انتخاب‌های صریح در فرم ویرایش حفظ می‌شوند.
- `ajaxProductSearch()` با `check_ajax_referer('osh_product_search')`، بررسی capability و سقف نتایج (`osh_admin_picker_search_limit`، پیش‌فرض ۳۰) جست‌وجوی محصول را برای انتخابگرها فراهم می‌کند؛ `admin.js` نتایج AJAX را با حفظ ویژگی‌های `data-osh-filter-select` و `data-osh-ajax-search` نمایش می‌دهد.
- `pageCampaigns()` فهرست کمپین‌ها را صفحه‌بندی می‌کند و شمارش‌های انتخاب/وضعیت را فقط روی کمپین‌های نمایش‌داده‌شده و ورودی‌های محدود محاسبه می‌کند؛ لینک‌های صفحه‌بندی اضافه شدند.
- تمام handlerهای `admin_post_osh_*` جدید از مسیر `guard()` عبور می‌کنند و بررسی‌های static موجود حفظ شده‌اند.

### د) Automation و صف اعلان‌ها (`includes/class-osh-automation.php`)

- اجرای قاعده به state ماندگار تبدیل شد: `scan` محصولات را با `chunkProductIds()` (keyset، بدون سقف ۱۰٬۰۰۰) و `chunkProducts()` (`wc_get_products` صفحه‌ای با `'paginate' => true`) اسکن می‌کند، سپس برای `block_channel` مرحله `release` ردیف‌های بلاک‌شده را صفحه‌ای بررسی/آزاد می‌کند.
- `processRuleTask()` فقط delta هر chunk را برمی‌گرداند (`matched/actions/blocked/released/...` و جزئیات جدید) تا state انباشته در chunkهای بعدی دوباره شمرده نشود؛ `finalizeRule()` در پایان اجرا می‌شود.
- اعلان‌ها در جدول `notifications` صف می‌شوند: کلید dedupe فعال از ارسال همزمان تکراری جلوگیری می‌کند، cooldown قابل تنظیم است و `drainNotificationQueue()` ارسال را با محدودیت تعداد/زمان، retry/backoff `[60, 300, 900, 1800, 3600]` و ثبت audit «پذیرش transport» در برابر «تحویل قطعی‌نشده» انجام می‌دهد؛ پس از موفقیت کلید فعال آزاد و cooldown ثبت می‌شود.

## ۳. تست‌ها و سخت‌سازی تست قبلی

### `tests/integration/test-phase4-scale.php` — ۱۸ بررسی (ثبت‌شده به‌عنوان `phase4-scale`)

| گروه | سناریو | نتیجه |
|---|---|---|
| تسک ۱۰٬۰۰۰ رکوردی | ساخت ۱۰٬۰۰۰ ردیف `price_history` فعال + `channel_prices`، enqueue تسک `undo_channel`، پردازش یک chunk ۵۰۰تایی و ذخیره cursor، بازیابی تسک `running` کهنه، توقف drain با سقف مرحله و ادامه تا پایان، پردازش دقیقاً ۱۰٬۰۰۰ رکورد بدون replay، بازگردانی همه قیمت‌ها به مالکیت `manual` و رد اجرای دوباره تسک تمام‌شده | ۷ PASS |
| Automation بیش از ۱۰٬۰۰۰ محصول | ساخت ۱۰٬۰۵۰ محصول واقعی WooCommerce در دسته اختصاصی با متادیتای قیمت/موجودی، قاعده اعلان `lte 1` روی تلگرام، checkpoint بعد از صفحه اول (۱۰۰ محصول)، اسکن کامل بدون قطع، صف‌شدن دقیقاً یک اعلان، drain یک‌باره با mock `pre_wp_mail` و بررسی محتوای ایمیل/audit با `transport_accepted=true` و `delivery_confirmed=false` | ۸ PASS |
| Preview کمپین | صفحه‌بندی محدود preview و حذف انتخاب خارج از دسته، محاسبه تخفیف از قیمت واقعی | ۲ PASS |
| Catch-up کمپین | ساخت ۵۵ کمپین منقضی و بستن همه در پیمایش چندصفحه‌ای با فیلتر اندازه صفحه ۱۰ + ثبت ۵۵ audit | ۱ PASS |

### تغییرات تست‌های موجود

- `tests/integration/test-remediation-queries.php`: انتظار قدیمی «بارگذاری کل کاتالوگ با `limit => -1`» به بررسی محدود و صفحه‌ای بودن `pickerProducts`، وجود `paginate => true`، نبود `limit -1` در سورس اصلی، و بررسی nonce/capability/سقف در `ajaxProductSearch` تغییر کرد.
- `tests/integration/queue-worker.php`: worker همزمانی فقط درخواست‌های `/bot` (کانکتور تحت تست) را stub/شمارش می‌کند و درخواست‌های loopback کرون/صف وردپرس دیگر به‌اشتباه به‌عنوان ارسال تلگرام شمرده نمی‌شوند.
- `tests/run-integration.sh`: مجموعه `phase4-scale` به فهرست `SUITES` اضافه شد.

## ۴. شواهد تست نهایی

| بررسی | نتیجه |
|---|---|
| PHP lint روی ۵۸ فایل PHP | **PASS — ۰ خطا** |
| تست‌های واحد (۵ فایل) | **PASS — ۹۵ بررسی، ۰ شکست** (`automation: 7`, `pricing: 39`, `release: 5`, `reports: 29`, `utils: 15`) |
| Integration — `phase4-scale` | **PASS — ۱۸ بررسی، ۰ شکست** |
| Integration — کل مجموعه‌ها (۳۰ مجموعه، WordPress 7.2، WooCommerce 11.3.2، HPOS، PHP 8.5.13، MariaDB موقت) | **PASS — ۵۹۵ بررسی، ۰ شکست** (شامل ۲۹ مجموعه قبلی + `phase4-scale`؛ `queue-concurrency` ۱۶/۱۶ و `automation-concurrency` ۴/۴) |
| ارسال واقعی تلگرام/بله با توکن واقعی | **NOT TESTED/BLOCKED** — تست‌ها فقط mock HTTP استفاده کردند. |
| SMTP/صندوق ایمیل واقعی | **NOT TESTED/BLOCKED** — تحویل با `pre_wp_mail` mock و ثبت صادقانه «پذیرش transport» بررسی شد. |
| خرید/پرداخت واقعی WooCommerce | **NOT TESTED/BLOCKED** |
| کرون/Action Scheduler روی هاست واقعی و بار همزمان مرورگر | **NOT TESTED** — پردازش با WP-CLI، mock و تست‌های همزمانی محلی بررسی شد. |
| Browser smoke، تست مستقل امنیت/نفوذ، PHPCS/WPCS، حذف/نصب روی هاست تولیدی، مهاجرت HPOS↔legacy، حداقل نسخه‌های WP/WC/PHP، دسترسی‌پذیری/مرورگرهای غیر Chromium | **NOT TESTED/BLOCKED** (طبق محدودیت‌های ثبت‌شده فازهای قبل؛ هارنس CDP/headless محلی `ERR_CONNECTION_REFUSED` داد و فقط CI تاریخی ۵۴/۵۴ موجود است). |

لاگ اجرای نهایی: `/data/data/com.termux/files/usr/tmp/opencode/full-test.log`.

## ۵. موارد باقی‌مانده/خارج از دامنه

- ارسال واقعی به کانال‌ها، SMTP واقعی، پرداخت واقعی، تست مستقل نفوذ و اجرای Action Scheduler روی هاست واقعی طبق سیاست پروژه BLOCKED/NOT TESTED است؛ هیچ تستی ادعای تحویل قطعی پیام/ایمیل ندارد.
- محدودیت نرخ/retry در سطح سرویس‌دهنده واقعی تلگرام/بله آزمایش نشده؛ رفتار محلی با صف، dedupe، cooldown و backoff پوشش داده شد.
- `docs/PHASE-4-REPORT.md` قدیمی دست‌نخورده ماند؛ این گزارش در ریشه پروژه (`PHASE-4-REPORT.md`) اضافه شد.
- هیچ push، deploy، tag یا تغییر تنظیمات سرور انجام نشد؛ شاخه `main` محلی جلوتر از `origin/main` است و انتشار با مجوز صریح مالک انجام می‌شود.

## ۶. معیارهای پذیرش فاز ۴

- [x] همه حلقه‌های داده‌ای اصلی (اعمال قواعد کانال، undo دسته/قیمت، همگام‌سازی کمپین، اعمال/پایان کمپین، automation و اعلان‌ها) chunkشده و بدون بارگذاری کامل کاتالوگ/تاریخچه در حافظه شدند.
- [x] صفحه‌بندی امن با cursor/keyset، بودجه زمانی/سقف صفحه/مرحله و ادامه پس از قطع با state ماندگار پیاده شد.
- [x] retry با backoff و dedupe/cooldown برای اعلان‌ها و بازیابی تسک/batch کهنه اضافه شد.
- [x] انتخابگرها/فهرست کمپین‌های مدیریت محدود و صفحه‌ای شدند و AJAX search با nonce/capability/سقف نتیجه اضافه شد.
- [x] تست مقیاس واقعی ۱۰٬۰۰۰ رکورد (تسک قیمت) و بیش از ۱۰٬۰۰۰ محصول (automation) و پیمایش چندصفحه‌ای ۵۵ کمپین اضافه و PASS شد.
- [x] lint/unit/integration کامل پس از تغییرات PASS شدند (۳۰ مجموعه، ۵۹۵ بررسی، ۰ شکست).
- [x] گزارش فاز نوشته و کامیت‌های محلی با Conventional Commits انجام شد؛ هیچ push/deploy انجام نشد.
