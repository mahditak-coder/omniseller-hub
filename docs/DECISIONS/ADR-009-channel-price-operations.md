# ADR-009: ثبت آیتم‌به‌آیتم اعمال قوانین کانال در Operation Center

- تاریخ: ۱۵ دسامبر ۲۰۲۶
- وضعیت: **Accepted as future direction — implementation NOT authorized** (تأیید مالک محصول، ۱۵ دسامبر ۲۰۲۶)
- زمینه: Phase 6 / Operation Center و Channel Pricing

## زمینه

اعمال قوانین کانال (`OSH_Plugin::applyChannelRules()`) امروز مستقیم و Inline انجام می‌شود: برای هر محصول/Variation/کانال، `channel_prices` و `price_history` نوشته می‌شوند. در نتیجه:

- نتیجه هر آیتم در Operation Center دیده نمی‌شود.
- اگر در میانه کار خطا رخ دهد، بخشی اعمال شده و بخشی نه.
- Retry، Dead Letter و Preview به‌صورت یکپارچه با صف Batch وجود ندارد.

در مقابل، تغییر قیمت ووکامرس از `OSH_Batches` عبور می‌کند و آیتم‌های اتمیک، Retry و Operation Center دارد.

## گزینه‌ها

### گزینه A — حفظ وضعیت فعلی
- مزیت: بدون Migration، ساده.
- عیب: ناسازگاری تجربه و نبود نتیجه آیتم‌به‌آیتم.

### گزینه B — انتقال اعمال قوانین کانال به صف Batch موجود
- افزودن ستون `channel_key` به جدول `batches` (نه `batch_items`).
- هر اجرای اعمال قانون برای هر کانال یک Batch جدا می‌سازد.
- `applyItem()` بر اساس `batch.channel_key` شاخه کانال را اجرا می‌کند.
- کلید یکتای `batch_items (batch_id, product_id, variation_id)` دست‌نخورده می‌ماند.
- Undo از `price_history` با `batch_id` استفاده می‌کند.
- مزیت: یک صف، یک Operation Center، Retry/Dead Letter موجود، بدون جدول جدید.
- ریسک: Migration یک ستون با Default، تغییر مسیر نوشتن قیمت کانال، تست بازگردانی.

### گزینه C — جدول صف جداگانه کانال
- رد می‌شود: تکرار صف و Operation Center.

### گزینه D — ساخت یک Job برای هر آیتم کانال
- رد می‌شود: انفجار تعداد Job و کاهش کارایی.

## تصمیم پیشنهادی

گزینه **B** به‌عنوان جهت آینده پذیرفته شده است، اما **اجرای آن مجاز نیست** تا زمانی که یک نیاز عملیاتی مشخص برای عملیات قیمت کانال در Operation Center ایجاد شود. در آن صورت با ADR جدید و تأیید انسانی بررسی می‌شود.

گزینه **B** در یک فاز جداگانه، پس از:

1. Migration نسخه‌بندی‌شده `batches.channel_key` با Default `woocommerce` (بدون Backfill مخرب).
2. شاخه `channel_price` در `applyItem()` با تراکنش و تاریخچه.
3. تبدیل `applyChannelRules(false)` به ساخت Batch (Preview Inline بماند).
4. تست Regression برای قیمت کانال، کمپین فعال، Undo و Dead Letter.
5. بررسی سازگاری با Batchهای موجود.

## پیامدها

- تا زمان تصویب، اعمال قوانین کانال Inline می‌ماند و در Operation Center به‌صورت Batch دیده نمی‌شود.
- این یک محدودیت شناخته‌شده است، نه یک قابلیت کامل‌شده.

## معیار پذیرش پس از اجرا

- [ ] اعمال قانون کانال یک Batch با آیتم‌های مستقل بسازد.
- [ ] نتیجه هر آیتم در Operation Center و Workspace دیده شود.
- [ ] Retry/Dead Letter کار کند.
- [ ] Undo قیمت کانال را بازگرداند.
- [ ] Batchهای قدیمی بدون Migration مخرب خوانده شوند.
- [ ] تست‌های کانال/کمپین/Operation Center PASS.
