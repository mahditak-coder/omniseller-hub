# گزارش فاز ۲ — رفع باگ حذف پیام منتشرشده

- **تاریخ:** 2026-12-17
- **شاخه کاری:** `main`
- **نسخه افزونه:** `1.11.1`
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، ارسال واقعی به کانال یا تغییر تنظیمات سرور.
- **کامیت‌های فاز:** `3f2dee7` (رفع کد) و `c33f68b` (تست‌ها) + کامیت گزارش.

## ۱. مسیر باگ (کنترلر → سرویس → دیتابیس → UI)

1. **رویداد حذف محصول:** هوک `before_delete_post` در `omniseller-hub/omniseller-hub.php` تابع `forgetProductOperations()` را صدا می‌زند.
2. **ثبت در دیتابیس/صف:** برای هر کانال پیام‌رسان (`telegram`، `bale`) که وضعیت منتشرشده ذخیره‌شده دارد، `enqueue()` job از نوع `unpublish_product` با `product_id` و `remote_id` ذخیره‌شده می‌سازد و سپس ردیف‌های `channel_product_state` را پاک می‌کند. jobهای همگام‌سازی/انتشار در انتظار هم لغو می‌شوند.
3. **پردازش job:** `processJob()` پیش از فراخوانی کانکتور، اکشن را بررسی می‌کند. کد قبلی فقط `publish_product` و `sync_product` را مجاز می‌دانست؛ بنابراین `unpublish_product` با خطای «اقدام ناشناخته: telegram/unpublish_product» و وضعیت `failed` رد می‌شد.
4. **کانکتور:** متد `unpublish()` و مسیر `deliver()` در `includes/class-osh-connectors.php` از قبل وجود داشتند و `deleteMessage` را با `chat_id` و `message_id` ذخیره‌شده صدا می‌زدند؛ ولی هرگز اجرا نمی‌شدند.
5. **UI:** برچسب فارسی `unpublish_product` («برداشتن پیام») در صفحه گزارش/عملیات وجود دارد و job ناموفق با امکان retry نمایش داده می‌شود. صفحه محصول وضعیت انتشار کانال را نشان می‌دهد؛ در این فاز فقط مسیر حذف محصول (نه دکمه دستی جدید) مطابق دامنه P0-1 اصلاح شد.

## ۲. بازتولید باگ

با یک محصول ساختگی دارای وضعیت `published` و `remote_id=777` در کانال تلگرام (با mock پاسخ HTTP) محصول حذف و job ساخته‌شده پردازش شد:

- قبل از رفع: `requests=[]` و job با خطای `اقدام ناشناخته: telegram/unpublish_product` در وضعیت `failed` ماند؛ `deleteMessage` هرگز صدا زده نشد (۲ شکست از ۲ بررسی).
- پس از رفع: درخواست `deleteMessage` با `chat_id` و `message_id=777` ارسال شد و job با وضعیت `done` تمام شد (۲ از ۲ موفق).

## ۳. تغییرات کد

### `omniseller-hub/omniseller-hub.php` (`processJob`)

- نگاشت capability اکشن‌ها اضافه شد: `publish_product → push_product`، `sync_product → sync_product`، و `unpublish_product → unpublish_product`.
- اکشن `unpublish_product` فقط وقتی مجاز است که کانکتور آن را در `capabilities()` اعلام کرده باشد؛ بررسی آمادگی انتشار (وضعیت/لینک/قیمت/موجودی) برای آن انجام نمی‌شود چون محصول ممکن است حذف شده باشد و payload شامل `remote_id` ذخیره‌شده است.
- نگاشت `stateCapability` هم اصلاح شد تا `unpublish_product` از capability درست استفاده کند (قبلاً به اشتباه `sync_product` بود).
- مسیر موفق `resultState = unpublished` از قبل وضعیت را پاک/ثبت می‌کرد؛ چون محصول حذف شده `$stateProduct` تهی است و ثبت وضعیت برای محصول ناموجود انجام نمی‌شود، ولی job/audit به‌درستی بسته می‌شود.
- خطای API باعث `failed` با دلیل واقعی HTTP می‌شود و retry مدیریت‌شده (با job همان `remote_id`) امکان‌پذیر است. خطای شبکه‌ای مبهم مثل قبل `unknown` می‌ماند و خودکار دوباره ارسال نمی‌شود.
- `guard()` برای کاربر بدون دسترسی اکنون `wp_die(..., 403)` برمی‌گرداند تا پاسخ غیرمجاز صریحاً ۴۰۳ باشد (قبلاً status پیام ۰ بود).

## ۴. تست‌های اضافه‌شده

فایل جدید `omniseller-hub/tests/integration/test-delete-message.php` با ۱۲ بررسی و ثبت آن در `tests/run-integration.sh`:

| # | سناریو | نتیجه |
|---|---|---|
| ۱ | برچسب فارسی job `unpublish_product` در UI | PASS |
| ۲ | حذف محصول منتشرشده job صحیح با `remote_id` می‌سازد | PASS |
| ۳ | موفقیت تلگرام: فراخوانی `deleteMessage` با توکن، `chat_id` و `message_id` درست، job=`done` | PASS |
| ۴ | پاک‌شدن `channel_product_state` پس از حذف موفق | PASS |
| ۵ | اجرای دوباره job موفق: بدون ارسال دوباره `deleteMessage` و `attempts=1` (idempotent) | PASS |
| ۶ | حذف محصولی که هرگز منتشر نشده: بدون job و بدون فراخوانی HTTP | PASS |
| ۷ | بله: فراخوانی `deleteMessage` روی هاست بله با شناسه‌های ذخیره‌شده | PASS |
| ۸ | خطای API تلگرام (HTTP 403): job=`failed` با دلیل واقعی و `attempts=1` | PASS |
| ۹ | عدم دسترسی: کاربر subscriber نمی‌تواند job حذف ناموفق را retry کند (۴۰۳) | PASS |
| ۱۰ | nonce جعلی مدیر: retry رد می‌شود (۴۰۳) | PASS |
| ۱۱ | retry مجاز مدیر: job از `failed` به `pending` با `attempts=0` برمی‌گردد | PASS |
| ۱۲ | اجرای retry: `deleteMessage` با همان `remote_id` اصلی ارسال و job=`done` می‌شود | PASS |

## ۵. شواهد تست نهایی (روی `main`)

| بررسی | نتیجه |
|---|---|
| PHP lint روی ۵۲ فایل PHP | **PASS — ۰ خطا** |
| تست‌های واحد (۵ فایل) | **PASS — ۹۵ بررسی، ۰ شکست** (`automation: 7`, `pricing: 39`, `release: 5`, `reports: 29`, `utils: 15`) |
| Integration — مجموعه `delete-message` | **PASS — ۱۲ بررسی، ۰ شکست** |
| Integration — کل مجموعه‌ها (۲۷ مجموعه، WordPress 7.2، WooCommerce 11.3.2، PHP 8.5.13) | **PASS — ۵۵۶ PASS، ۰ FAIL** |
| ارسال واقعی به تلگرام/بله با توکن واقعی | **NOT TESTED/BLOCKED** — مجوز/توکن واقعی در دسترس نیست؛ تست با mock HTTP انجام شد. |
| Browser smoke | **NOT TESTED** در این فاز (محدودیت هارنس محلی از فاز ۰/۱). |

## ۶. موارد باقی‌مانده/خارج از دامنه

- دکمه مستقل «برداشتن پیام» برای محصول موجود در صفحه محصول در این فاز اضافه نشد؛ دامنه P0-1 مسیر حذف پیام هنگام حذف محصول بود. در صورت نیاز محصولی، افزودن action مستقل باید در فاز UI/محصول بررسی شود.
- رفع race صف (P0-2) و بقیه یافته‌های `AUDIT.md` در فازهای بعدی طبق برنامه.
- remote/push/deploy انجام نشد؛ شاخه `main` محلی جلوتر از `origin/main` است و انتشار با مجوز صریح مالک انجام می‌شود.

## ۷. معیارهای پذیرش فاز ۲

- [x] مسیر کامل حذف پیام (کنترلر/هوک، صف، پردازش، کانکتور، دیتابیس/وضعیت، UI label) بررسی شد.
- [x] باگ قبل از تغییر کد بازتولید شد.
- [x] `unpublish_product` با capability درست مجاز شد و `deleteMessage` روی تلگرام و بله صدا زده شد.
- [x] تست حالت موفق، خطای API، عدم دسترسی (subscriber و nonce جعلی)، حذف تکراری/idempotent و محصول منتشرنشده اضافه شد.
- [x] تست‌های موجود و lint/unit/integration پس از تغییرات PASS شدند.
- [x] گزارش فاز نوشته و کامیت محلی انجام شد؛ هیچ push/deploy انجام نشد.
