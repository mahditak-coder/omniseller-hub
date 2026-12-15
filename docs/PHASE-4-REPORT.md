# Phase 4 Report — Channel Synchronization and Connector Feasibility

- تاریخ: ۱۵ دسامبر ۲۰۲۶
- شاخه: `phase-4-channel-sync`
- نسخه: `1.6.0`
- وضعیت: **COMPLETE برای Scope درخواستی** · **LIVE CHANNELS: BLOCKED** (بدون توکن/دسترسی واقعی)
- هیچ پیام واقعی ارسال نشد و هیچ API تولیدی فراخوانی نشد؛ تست‌ها روی نصب دورانداختنی `runtime/ci-repro` با HTTP جعلی.

## ۱. بررسی معماری Connector

- قرارداد `OSH_Connector_Contract` در `includes/class-osh-connectors.php:12` شامل `key`, `label`, `capabilities`, `status`, `test`, `deliver` است.
- رجیستری `OSH_Connector_Registry` سه پیاده‌سازی دارد: `woocommerce`, `telegram`, `torob`.
- `status()` بین `configured` و `verified` تفکیک می‌کند؛ `verified` فقط با شاهد واقعی (Job موفق یا یکپارچگی بومی) است.
- وضعیت محصول در کانال در `includes/class-osh-channel-state.php` نگه‌داری می‌شود.
- صف کانال از `processJob()` و قرارداد `deliver()` استفاده می‌کند؛ Unknown، Retry، Idempotency و Reconciliation در Phase 3 ساخته شد.

## ۲. قابلیت‌های واقعی هر کانال پس از این فاز

| کانال | قابلیت‌های اعلام‌شده | واقعیت |
|---|---|---|
| WooCommerce | `catalog`, `test` | کاتالوگ/سفارش بومی؛ هیچ Push خارجی لازم نیست. `push_price`/`push_stock`/`pull_orders` که قبلاً اعلام شده بودند حذف شدند چون کد واقعی نداشتند. |
| Telegram | `push_product`, `sync_product`, `test` | انتشار پیام و ویرایش همان پیام پیاده‌سازی شد. دریافت سفارش **ندارد**. تحویل زنده BLOCKED. |
| Torob | `feed` | فقط فید؛ در محصول نهایی باید حذف شود (این فاز توسعه‌اش نداد). |
| Bale | ثبت نشده | فقط امکان‌سنجی مستند؛ هیچ کد یا ادعایی نیست. |

ماتریس قابلیت‌ها در صفحه کانال‌ها نمایش داده می‌شود و مستقیماً از `capabilities()` هر Connector می‌آید.

## ۳. قابلیت‌های پیاده‌سازی‌شده

- **ویرایش پیام منتشرشده تلگرام** برای همگام‌سازی قیمت/موجودی (`sync_product`):
  - `editMessageCaption` برای پست تصویری و `editMessageText` برای پست متنی.
  - استفاده از `message_id` ذخیره‌شده؛ هیچ پیام جدیدی ساخته نمی‌شود.
  - `400 message is not modified` به‌عنوان موفقیت idempotent.
- **ثبت نوع پیام** (`remote_kind = text/photo`) در وضعیت کانال.
- **صف یکتا (Dedupe):** تغییرات پیاپی یک محصول فقط یک Job همگام‌سازی در انتظار می‌سازد (`dedupe_key = sync:telegram:<product>`).
- **زنجیره تغییر:** ذخیره محصولی که پست منتشرشده دارد → Job همگام‌سازی؛ تغییر هم‌زمان با ارسال → یک Job جبرانی پس از پایان.
- **چرخه عمر:** حذف محصول، وضعیت کانال و Jobهای در انتظار آن را پاک/لغو می‌کند؛ حذف Variation، همگام‌سازی والد را صف می‌کند.
- **متن پیام** موجود/ناموجود را نشان می‌دهد.
- **تست اتصال تلگرام** اکنون صریح می‌گوید توکن معتبر است اما دسترسی کانال هنوز تأیید نشده.

## ۴. محدودیت‌های API

- **Telegram:** ویرایش فقط برای پیام‌هایی است که ربات ارسال کرده و `message_id` دارد؛ پس از حذف دستی پیام در کانال، ویرایش با خطای «not found» شکست می‌خورد. محدودیت نرخ و مجوز مدیر کانال اعمال می‌شود. آزمون زنده BLOCKED.
- **Bale:** مستندات رسمی می‌گوید API سازگار با تلگرام است (`https://tapi.bale.ai/bot<token>/...`)، با `sendMessage`, `sendPhoto`, `editMessageText`, `editMessageCaption`, `deleteMessage`, `getUpdates`, webhook روی پورت‌های ۴۴۳/۸۸ و محدودیت ۲۰ پیام/ثانیه و ۱۲۰/دقیقه per chat. هیچ آزمون واقعی انجام نشده. جزئیات: `docs/BALE-FEASIBILITY.md`.
- **Torob:** پذیرش بازارگاه تأییدنشده و در Scope محصول نهایی نیست.

## ۵. Migration و تغییرات DB

Migration نسخه `1.6.0`:

- `jobs.dedupe_key varchar(191) NOT NULL DEFAULT ''` + ایندکس.
- `channel_product_state.remote_kind varchar(20) NOT NULL DEFAULT ''`.

بدون DROP، بدون Backfill، سازگار با ردیف‌های قدیمی (مقدار پیش‌فرض).

## ۶. تست‌ها

| لایه | تعداد | نتیجه |
|---|---|---|
| PHP lint | همه فایل‌ها | **PASS** |
| تست واحد | ۷۰ | **PASS** |
| تست یکپارچه (۱۲ مجموعه) | ۱۷۱ | **PASS** |
| مرورگر Chromium/CDP | ۲۴ | **PASS** |
| Phase 4 مستقل | ۱۸ | **PASS** |

پوشش Phase 4: قابلیت‌های اعلام‌شده، عدم ادعای دریافت سفارش، نبود بله در Registry، متن موجودی، ثبت `remote_id` و `remote_kind`، صف خودکار با Dedupe، ویرایش موفق، `not modified`، Timeout → Unknown، تطبیق دستی، و پاک‌سازی وضعیت/Job با حذف محصول.

## ۷. ریسک‌های باقی‌مانده

- همه رفتارهای Telegram با HTTP جعلی تست شده‌اند، نه API واقعی.
- اگر پیام در کانال دستی حذف شود، Sync شکست می‌خورد و نیازمند انتشار مجدد است.
- `remote_kind` برای ردیف‌های قدیمی خالی است و به‌طور پیش‌فرض `text` فرض می‌شود؛ ممکن است پیام تصویری قدیمی با `editMessageText` شکست بخورد.
- Bale هیچ کد، توکن یا آزمون زنده ندارد.
- Torob هنوز بخشی از محصول است (حذف = Phase جداگانه).
- دریافت سفارش از کانال پیاده نشده است.

## ۸. معیارهای پذیرش

- [x] بازبینی معماری Connector
- [x] ارزیابی Telegram بر اساس API رسمی
- [x] امکان‌سنجی مستند Bale بدون ادعای قابلیت
- [x] Capabilityهای صریح و قابل مشاهده
- [x] طراحی انتشار/به‌روزرسانی قیمت و موجودی/وضعیت انتشار
- [x] حفظ Unknown، Retry، Idempotency و Reconciliation
- [x] مشخص‌بودن آنچه هر کانال دارد/ندارد
- [x] WooCommerce منبع حقیقت
- [x] جلوگیری از پیام/تغییر تکراری
- [x] عدم توسعه دریافت سفارش بدون تأیید
- [x] بدون عملیات واقعی/توکن واقعی
- [x] بدون توسعه Torob یا چند انبار
- [x] تست‌های Connector/Integration/Idempotency/Failure/Unknown

## ۹. Commit و CI

- Commit: روی شاخه `phase-4-channel-sync` (برای SHA دقیق: `git log --oneline -1`).
- GitHub Actions پس از Push در گزارش Milestone ثبت می‌شود.

## ۱۰. موارد نیازمند تصمیم انسانی

1. انجام Spike واقعی Telegram با توکن مالک و کانال آزمایشی.
2. انجام Spike واقعی Bale و سپس پیاده‌سازی سطح ۱.
3. تعریف جریان دریافت سفارش از کانال (سطح ۲) یا صریحاً خارج از Scope نگه داشتن آن.
4. سیاست برخورد با پیام دستی حذف‌شده در کانال (انتشار مجدد خودکار یا دستی).
5. حذف نهایی Torob.
6. حذف یا اختیاری‌کردن تخصیص/چند انبار طبق ADR-002.
