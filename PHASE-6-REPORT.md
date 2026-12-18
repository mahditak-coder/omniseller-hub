# گزارش فاز ۶ — امنیت، سخت‌سازی ورودی‌ها و چک‌لیست امنیتی

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.12.0`
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، ارسال واقعی به کانال/ایمیل، تغییر تنظیمات سرور یا دست‌زدن به `dist/` و گزارش‌های تاریخی `docs/PHASE-*-REPORT.md`.
- **کامیت‌های کد/تست/سند:** `0df4960` (سخت‌سازی ورودی درخواست‌ها)، `8653f89` (رد متادیتای آرایه‌ای آپلود)، `9e238d6` (تست‌های رگرسیون امنیتی)، `fe52d4c` (چک‌لیست امنیتی) و کامیت این گزارش.

## ۱. اهداف فاز و وضعیت

| هدف فاز ۶ (AGENTS.md) | اقدام انجام‌شده | نتیجه |
|---|---|---|
| اعتبارسنجی/sanitize همه ورودی‌ها | helperهای مرکزی ورودی اسکالر/آرایه/عدد/کلید در `OSH_Plugin` اضافه شد؛ خواندن‌های مستقیم `$_GET`/`$_POST` در هندلرهای مدیریتی به این helperها منتقل شد تا آرایه هرگز به cast رشته/عدد تبدیل نشود. `reportFilters()`، `OSH_Orders::createManual()`، `OSH_Tracking` (GET/کوکی) و `OSH_Media` (متادیتای `$_FILES`) نیز ورودی آرایه‌ای/غیراسکالر را رد می‌کنند. | PASS |
| Escape همه خروجی‌ها | `notice()` ورودی را اسکالر و `sanitize_text_field(rawurldecode(...))` می‌کند، نوع را به `success`/`error` محدود و خروجی را escape می‌کند. بررسی PHPCS با sniffهای امنیتی روی کل کد Runtime بدون خطاست. | PASS |
| Nonce + capability همه اکشن‌ها و Prepared SQL | بازبینی کامل ۴۹ هوک `admin_post_osh_*` (همه به `guard()` مستقیم یا از طریق متد واسط می‌رسند)، دو مسیر AJAX admin-only با nonce و capability، و کوئری‌ها با `prepare()`/format/کست‌های امن؛ تأیید با تست‌های static و یکپارچه. | PASS |
| بازبینی جداگانه مسیرهای آپلود، AJAX/REST، Webhook و احراز هویت | آپلود: بررسی اسکالر بودن `error/tmp_name/name/size/type` پیش از هر cast، سقف حجم، مجوز `upload_files`، MIME/امضای واقعی فایل و پاک‌سازی آپلود یتیم. AJAX: فقط دو اکشن مدیر با nonce. REST/Webhook/Auth: هیچ مسیر ثبت‌شده، `wp_ajax_nopriv_*` یا endpoint سفارشی وجود ندارد. | PASS (کد) / موارد زنده BLOCKED |
| بررسی فایل‌های حساس، مجوز فایل‌ها و لاگ‌های دارای داده کاربر | بسته Runtime فقط فایل‌های لازم را شامل می‌شود؛ افزونه مجوز فایل/تنظیمات سرور را تغییر نمی‌دهد؛ هیچ `error_log`/dump دیباگ یا secret هاردکد وجود ندارد؛ توکن‌ها با sodium رمز شده و با `redactToken()` از پیام/خطا حذف می‌شوند؛ داده شخصی موجود در Audit/اعلان‌ها فقط در مسیرهای مدیریتی و با escape نمایش داده می‌شود؛ Uninstall با تأیید صریح داده‌ها را پاک می‌کند. | PASS (سطح افزونه) / هاست واقعی NOT TESTED |
| خروجی `SECURITY.md` با چک‌لیست و وضعیت هر مورد | فایل `omniseller-hub/SECURITY.md` با ۱۵ کنترل اصلی، جدول وضعیت `PASS`/`BLOCKED`/`NOT TESTED`، بررسی جداگانه مسیرهای حساس، شواهد آزمون‌ها و ریسک‌های باقی‌مانده اضافه شد. | انجام‌شده |

## ۲. تغییرات اصلی

### الف) سخت‌سازی ورودی‌ها (`omniseller-hub/omniseller-hub.php`)

- helperهای جدید/استفاده‌شده: `scalarInput()`، `arrayInput()`، `hasInput()`، `getInput()`، `postInput()`، `getText()`، `postText()`، `getKey()`، `postKey()`، `getInt()`، `postInt()`، `postFiniteNumber()`، `getAbsint()`، `postAbsint()`، `postArray()`، `postHas()`، `postBool()`، `hasUpload()`، `postIdList()` و `postKeyList()`.
- `wp_unslash` یک‌بار در نقطه خواندن انجام می‌شود؛ castها فقط پس از `is_scalar()`؛ ورودی آرایه‌ای/غیراسکالر به مقدار امن تبدیل یا در اعتبارسنجی رد می‌شود.
- `postFiniteNumber()` ورودی آرایه‌ای مبلغ را «نامعتبر» می‌داند (نه صفر معتبر) و در همه هندلرهای قیمت/کمپین/قاعده کانال استفاده شد.
- `notice()` از خواندن امن GET، `rawurldecode` + `sanitize_text_field` و escape خروجی استفاده می‌کند.
- `reportFilters()` تاریخ‌ها و کانال غیراسکالر را رد می‌کند؛ `priceHistoryExport()` و `createManualOrderHandler()` همچنان ورودی را به توابع داخلی امن می‌دهند.

### ب) لایه‌های دیگر

- `OSH_Orders::createManual()`: استخراج امن اسکالر برای `product_id`، `variation_id`، `qty`، `source`، `status`، `customer`، `phone` و `note` پیش از cast/sanitize.
- `OSH_Tracking`: خواندن `osh_channel`/`osh_campaign` از GET و کوکی‌ها فقط برای مقادیر اسکالر با `sanitize_key`/`absint` و `wp_unslash`؛ ورودی آرایه‌ای «نامشخص» می‌ماند.
- `OSH_Media::validateUpload()` و `handleUpload()`: رد فوری آرایه‌ای بودن هر یک از فیلدهای `$_FILES` پیش از cast؛ استفاده از `wp_unslash` برای ورودی فایل؛ حفظ رفتار پیام‌های خطای فارسی و allowlist فرمت‌های تصویر/ویدیو.

### ج) تست‌ها و مستندات

- تست‌های واحد PHPUnit برای رد متادیتای آرایه‌ای آپلود (`TemplatesAndMediaTest`).
- تست‌های یکپارچه PHPUnit برای `notice()` (sanitize/escape و نادیده‌گرفتن آرایه)، `reportFilters()`، `createManual()`، `validateUpload()`/`handleUpload()` و نبود سطح AJAX/REST/Webhook عمومی (`SecurityAccessTest`).
- تست‌های یکپارچه قدیمی برای همان موارد در `test-security.php` و کوکی آرایه‌ای در `test-tracking.php` تکمیل شدند.
- `omniseller-hub/SECURITY.md` به‌عنوان خروجی رسمی فاز اضافه شد؛ سند تاریخی `omniseller-hub/docs/SECURITY_AUDIT.md` و `docs/PHASE-6-REPORT.md` قدیمی دست‌نخورده ماندند.

## ۳. شواهد تست نهایی (اجرای محلی)

| بررسی | نتیجه واقعی |
|---|---|
| `bash bin/lint.sh` (syntax PHP/JS + PHPCS متمرکز) | **PASS** |
| PHPStan سطح ۵ | **PASS — ۰ خطا** (فقط هشدار محیطی بارگذاری turbo extension در Termux) |
| PHPUnit unit | **PASS — 21 tests, 184 assertions** |
| PHPUnit integration (WP 7.2 / WooCommerce 11.3.2 / دیتابیس `osh_phpunit_test`) | **PASS — 22 tests, 235 assertions** |
| تست‌های واحد قدیمی | **PASS — ۵ فایل، ۰ شکست** |
| مجموعه‌های یکپارچه WP-CLI | **PASS — ۳۰ مجموعه، ۰ شکست** |
| PHPCS امنیتی مستقیم (`ValidatedSanitizedInput`, `EscapeOutput`, `SafeRedirect`) روی کد Runtime | **PASS — ۰ خطا** |
| `bash bin/build-plugin.sh` | **PASS — ۳۰ فایل Runtime، `build/omniseller-hub-1.12.0.zip` (۳۷۹۸۲۵ بایت)، SHA-256: `bf0b7a3e0a8d451fb1d717efa580e26773ed4cc6048f3f8a9876b08e2d3c0b40`** |

## ۴. موارد BLOCKED / NOT TESTED (صادقانه)

- **ارسال واقعی تلگرام/بله، محدودیت نرخ واقعی سرویس‌ها، تحویل واقعی SMTP و پرداخت/Checkout واقعی:** BLOCKED/NOT TESTED بدون توکن/سرویس/پذیرنده واقعی؛ تست‌ها فقط Mock/HTTP جعلی محلی دارند.
- **مجوز واقعی فایل‌ها، TLS/WAF، پیکربندی وب‌سرور/دیتابیس، محافظت از `wp-config.php`، لاگ‌های شخص ثالث و سیاست نگهداری/backup:** NOT TESTED (خارج از دامنه کد افزونه).
- **تست نفوذ مستقل، ابزارهای امنیتی شخص ثالث و انطباق کامل با استاندارد WordPress/WPCS:** NOT TESTED / ادعا نمی‌شود؛ فقط ruleset متمرکز `phpcs.xml.dist` و sniffهای امنیتی PASS هستند.
- **ماتریس نسخه‌های حداقل PHP 8.0 / WordPress 6.0 / WooCommerce 8.0، مهاجرت HPOS↔Legacy، Uninstall روی داده Production، کرون/Action Scheduler روی هاست واقعی، مرورگرهای غیر Chromium و دسترس‌پذیری کامل:** NOT TESTED.
- **اجرای واقعی GitHub Actions پس از push:** NOT TESTED؛ push انجام نشده است.

## ۵. کامیت‌های فاز ۶

- `0df4960` — `fix(security): reject array-shaped request input`
- `8653f89` — `fix(media): reject array-shaped upload metadata`
- `9e238d6` — `test(security): cover array-shaped input and notice escaping`
- `fe52d4c` — `docs(security): add Phase 6 security checklist`
- کامیت بعدی: `docs: add phase 6 report`

## ۶. معیارهای پذیرش فاز ۶

- [x] همه ورودی‌های مدیریتی/عمومی از مسیرهای امن اسکالر/sanitize عبور می‌کنند و آرایه‌ها نشت نمی‌کنند.
- [x] خروجی‌ها escape می‌شوند و بررسی PHPCS امنیتی روی کد Runtime خطا ندارد.
- [x] همه اکشن‌ها nonce + capability دارند و مسیرهای AJAX/REST/Webhook/Auth جداگانه بازبینی شدند.
- [x] آپلودها پیش از پردازش از نظر ساختار، حجم، نوع و امضای واقعی فایل اعتبارسنجی می‌شوند.
- [x] فایل‌های حساس، مجوزها، توکن‌ها و لاگ‌های دارای داده کاربر بررسی و موارد هاستی صادقانه NOT TESTED ثبت شدند.
- [x] `omniseller-hub/SECURITY.md` با چک‌لیست و وضعیت هر مورد ایجاد شد.
- [x] تست‌های رگرسیون اضافه شدند و همه لایه‌های آزمون/تحلیل/ساخت محلی سبزند.
- [x] تغییرات در کامیت‌های کوچک محلی با Conventional Commits ثبت شدند؛ بدون push/deploy.
