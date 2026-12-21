# OmniSeller Hub — چک‌لیست امنیتی

- **نسخه افزونه:** `1.16.4` (اسکیمای دیتابیس `1.14.0`؛ بازنشستگی چند انبار و تخصیص سهم کانال)
- **تاریخ بازبینی:** 2026-12-20
- **دامنه:** کد Runtime افزونه (`omniseller-hub.php`، `uninstall.php`، `includes/`، `assets/`) و تست‌های این مخزن.
- **ماهیت بازبینی:** خودارزیابی کد و آزمون‌های خودکار محلی؛ **جای تست نفوذ مستقل را نمی‌گیرد.**

> علامت‌ها: **PASS** = بررسی کد + آزمون/ابزار محلی؛ **BLOCKED** = نیازمند توکن/سرویس/دسترسی واقعی؛ **NOT TESTED** = خارج از محیط یا آزمون‌نشده.

## ۱. چک‌لیست اصلی

| # | کنترل | وضعیت | شاهد / توضیح |
|---|---|---|---|
| 1 | اعتبارسنجی/پاک‌سازی همه ورودی‌ها | PASS | لایه مشترک `scalarInput`/`getInput`/`postInput`/`postText`/`postKey`/`getInt`/`postInt`/`postAbsint`/`postFiniteNumber`/`postArray`/`postIdList`/`postKeyList` در `omniseller-hub.php`. ورودی آرایه‌ای به‌جای تبدیل به رشته/عدد، رد یا خالی می‌شود. `reportFilters()` و `OSH_Orders::createManual()` نیز ورودی غیراسکالر را رد می‌کنند. اعداد با `parseFiniteNumber()` فقط متناهی پذیرفته می‌شوند. |
| 2 | Escape همه خروجی‌ها | PASS | خروجی‌های HTML با `esc_html`، `esc_attr`، `esc_url`، `esc_textarea` و `wp_kses_post` تولید می‌شوند. `notice()` فقط نوع `success`/`error` را می‌پذیرد، `rawurldecode` را با `sanitize_text_field` پاک و با `esc_html` چاپ می‌کند. PHPCS sniff `WordPress.Security.EscapeOutput` روی کد Runtime خطا ندارد. |
| 3 | Nonce + Capability روی همه Actionها | PASS | `guard()` ابتدا `current_user_can(self::CAP)` (`manage_woocommerce`) و سپس `check_admin_referer()` را اجرا می‌کند. هر ۴۷ هوک `admin_post_osh_*` مستقیم یا از طریق متد واسط به `guard()` می‌رسند (آزمون static در PHPUnit و مجموعه legacy). |
| 4 | AJAX فقط برای مدیر و با Nonce | PASS | فقط دو اکشن `wp_ajax_osh_batch_status` و `wp_ajax_osh_product_search` وجود دارد؛ هر دو `check_ajax_referer` + `current_user_can(self::CAP)` دارند. هیچ `wp_ajax_nopriv_*` ثبت نشده است. |
| 5 | REST / Webhook / Authentication سفارشی | PASS (سطح کد) | هیچ `register_rest_route`، `rest_api_init`، Webhook عمومی یا endpoint ورود/احراز هویت سفارشی در کد افزونه وجود ندارد. مسیرهای عمومی فقط خواندن نشانگر first-party در `OSH_Tracking::capture()` است. |
| 6 | SQL پارامتری / Prepared Statements | PASS | کوئری‌های وابسته به ورودی با `$wpdb->prepare()` یا `insert`/`update`/`delete` با format معتبر اجرا می‌شوند. درج مستقیم متغیر در SQL فقط برای نام جدول‌های داخلی، قطعات ثابت وضعیت، نام lock/savepoint داخلی یا لیست شناسه‌های cast‌شده به `int` است. `uninstall.php` با `WP_UNINSTALL_PLUGIN` و گزینه صریح محافظت می‌شود. |
| 7 | آپلود فایل و رسانه | PASS | `OSH_Media::validateUpload()` خطاهای آپلود، سقف ۱۰MB عکس/۵۰MB ویدیو، متادیتای آرایه‌ای `$_FILES`، MIME با `wp_check_filetype_and_ext`، امضای واقعی عکس با `getimagesize` و هدر واقعی ویدیو با `looksLikeVideo` را بررسی می‌کند. `handleUpload()` از `media_handle_upload()` با allowlist MIME استفاده می‌کند. `saveProductMedia()` علاوه بر `guard()`، `upload_files` را می‌سنجد، در خطا آپلودهای یتیم همان درخواست را حذف می‌کند و Audit ثبت می‌کند. |
| 8 | رمزها و توکن‌ها | PASS | توکن تلگرام/بله فقط با sodium و کلید مشتق‌شده از `AUTH_KEY` رمز می‌شود؛ نبود sodium/کلید قوی یا مقدار قدیمی `plain:` fail-closed است. توکن در URL/پیام/خطا با `redactToken()` پاک می‌شود و در Audit فقط `has_token` ذخیره می‌شود. هیچ secret هاردکد یا `error_log`/dump دیباگ در کد نیست. |
| 9 | فایل‌های حساس و مجوز فایل‌ها | PASS (کد) / NOT TESTED (میزبان) | افزونه خودش مجوز فایل یا تنظیمات سرور را تغییر نمی‌دهد؛ بسته Runtime فقط فایل‌های لازم (`omniseller-hub.php`، `uninstall.php`، `readme.txt`، `LICENSE`، `includes/`، `assets/`، `languages/` شامل POT) را شامل می‌شود و توسعه/تست/مستندات/vendor را حذف می‌کند. آپلودها از مسیر استاندارد کتابخانه رسانه وردپرس می‌گذرند. **مجوز واقعی فایل‌ها، TLS/WAF، محدودیت‌های وب‌سرور و محافظت از `wp-config.php` روی میزبان واقعی NOT TESTED است.** |
| 10 | لاگ‌ها و داده شخصی کاربران | PASS (سطح افزونه) / NOT TESTED (زیرساخت) | افزونه IP/User-Agent/اثر انگشت دستگاه ذخیره نمی‌کند. جدول‌های Audit، اعلان‌ها و وضعیت کانال می‌توانند ایمیل گیرنده، شناسه چت/پیام، نام مشتری/محصول، یادداشت و متن خطای API را نگه دارند؛ این داده‌ها در جدول‌های اختصاصی افزونه و فقط در مسیرهای مدیریتی با capability و escape نمایش داده می‌شوند. Cooldown با hash کلید ساخته می‌شود. حذف داده با گزینه صریح Uninstall/پاک‌سازی تست‌شده است؛ **سیاست نگهداری/چرخش لاگ، لاگ‌های API شخص ثالث، backup/restore و دسترسی ادمین میزبان NOT TESTED است.** |
| 11 | Tracking و کوکی‌ها | PASS | `OSH_Tracking` فقط `osh_channel` و `osh_campaign` را با `sanitize_key`/`absint` و بررسی اسکالر بودن می‌خواند. کوکی‌ها `HttpOnly`، `SameSite=Lax` و در HTTPS `Secure` هستند؛ ورودی آرایه‌ای/نامعتبر منبع «نامشخص» می‌ماند. هیچ کلیک/بازدید با سفارش اشتباه نمی‌شود. |
| 12 | CSRF و Redirect | PASS | همه فرم‌های `admin-post` nonce دارند؛ ریدایرکت‌ها با `wp_safe_redirect` و پارامترهای تولیدی انجام می‌شوند. `SafeRedirect` sniff خطایی ندارد. |
| 13 | CSV Export | PASS | خروجی فقط با nonce/capability، بازه تاریخ اعتبارسنجی‌شده و کانال `sanitize_key` ساخته می‌شود؛ filename از این مقادیر امن ساخته می‌شود و همه سلول‌ها با `csvSafeCell()` در برابر فرمول‌های صفحه‌گسترده خنثی می‌شوند. |
| 14 | Rate Limit تماس‌های زنده کانال‌ها | BLOCKED / NOT TESTED | Retry هوشمند 429 و محافظت از ارسال دوباره در کد و آزمون Mock پیاده‌سازی/تست شده است؛ رفتار واقعی محدودیت نرخ تلگرام/بله بدون توکن و کانال واقعی قابل آزمون نیست. |
| 15 | تست نفوذ مستقل / انطباق کامل WPCS | NOT TESTED / NOT CLAIMED | این سند خودارزیابی است. PHPCS متمرکز (`phpcs.xml.dist`) PASS است، اما استاندارد کامل WordPress روی کد قدیمی تمیز نیست و ادعای انطباق کامل WPCS نمی‌شود. تست نفوذ مستقل و ابزارهای امنیتی شخص ثالث NOT TESTED است. |

## ۲. بررسی جداگانه مسیرهای حساس

### ورودی‌ها
- `GET`/`POST` فقط از طریق helperهای اسکالر خوانده می‌شوند؛ آرایه‌های تودرتو (مثل `product_id[]`، `amount[]`، `mode[]`) به مقدار پیش‌فرضِ امن تبدیل یا در اعتبارسنجی رد می‌شوند. مبلغ‌های عددی با `postFiniteNumber()` ورودی آرایه‌ای را نامعتبر می‌دانند، نه صفر معتبر.
- `notice()` ورودی `osh_notice`/`osh_type` را اسکالر، بدون slash، محدود به allowlist نوع و escape‌شده پردازش می‌کند. `reportFilters()` تاریخ‌ها و کانال آرایه‌ای را رد می‌کند.
- `$_FILES`: پیش از هر cast، همه فیلدهای `error/tmp_name/name/size/type` اسکالر بودن را می‌گذرانند؛ آرایه‌ای بودن بلافاصله رد می‌شود.
- `OSH_Orders::createManual()` فیلدهای عددی/متنی را از نظر اسکالر بودن بررسی و متن‌ها را با `sanitize_text_field` پاک می‌کند.

### AJAX
- `ajaxBatchStatus()` و `ajaxProductSearch()` هر دو admin-only هستند و nonce اختصاصی دارند؛ پاسخ‌ها فقط داده ساختاریافته محدود برمی‌گردانند و در UI با escape نمایش داده می‌شوند.

### Webhook / REST / Auth
- هیچ endpoint عمومی دریافت سفارش یا Webhook وجود ندارد و افزونه روش احراز هویت مستقلی اضافه نمی‌کند؛ کنترل دسترسی بر capability و nonce وردپرس تکیه دارد.

### آپلود
- فقط JPG/PNG/WebP واقعی برای عکس و MP4/M4V/MOV/WEBM واقعی یا لینک مستقیم با پسوند مجاز برای ویدیو پذیرفته می‌شود. SVG، HTML، فایل متنی با پسوند جعلی و صفحه ویدیو (مثل یوتیوب) رد می‌شوند. خطای ذخیره/اعتبارسنجی به پیام فارسی امن خلاصه می‌شود.

### فایل‌ها، مجوزها و لاگ‌ها
- نوشتن فایل فقط در خروجی CSV (`php://output`) و از طریق API رسانه وردپرس در آپلودها انجام می‌شود؛ هیچ نوشتن دلخواه در فایل‌سیستم، `exec`/`eval` یا `error_log` وجود ندارد.
- Audit/اعلان‌ها/وضعیت‌ها داده عملیاتی و در مواردی ایمیل گیرنده و شناسه پیام دارند؛ فقط مدیر مجاز به آن‌ها دسترسی دارد و خروجی UI escape می‌شود. نگهداری طولانی‌مدت و پاک‌سازی خودکار سابقه در این فاز اضافه نشد؛ Uninstall با گزینه صریح همه جدول‌ها/گزینه‌ها را پاک می‌کند.

## ۳. آزمون‌ها و شواهد خودکار (اجرای محلی)

| بررسی | نتیجه |
|---|---|
| `bash bin/lint.sh` (syntax PHP/JS + PHPCS متمرکز) | PASS |
| PHPStan سطح ۵ | PASS — ۰ خطا (هشدار بارگذاری turbo extension فقط محیط Termux) |
| PHPUnit unit | PASS — 51 tests, 25,337 assertions (1.16.4) |
| PHPUnit integration (WP 7.2 / WooCommerce 11.3.2 / دیتابیس `osh_phpunit_test`) | PASS — 48 tests, 769 assertions (1.16.3) |
| Legacy unit (۵ فایل) | PASS — ۱۵ بررسی، ۰ شکست |
| Legacy WP-CLI integration (۳۱ مجموعه) | PASS — 631 بررسی، ۰ شکست (1.16.4) |
| ساخت بسته قطعی Runtime | PASS — ۳۸ فایل، ZIP `build/omniseller-hub-1.16.4.zip` (476,045 بایت) و checksum SHA-256 `3b21e556162fbdead9fae6b029bab0447f12f450b1b172677af366db47fe232f` هم‌خوان |
| Browser Chromium/CDP | PASS — Jungle QA ۶۵/۶۵ در 1.16.2/1.16.3، ۰ خطای کنسول/شبکه |
| `phpcs --standard=WordPress --sniffs=WordPress.Security.ValidatedSanitizedInput,WordPress.Security.EscapeOutput,WordPress.Security.SafeRedirect` روی کد Runtime | PASS — ۰ خطا |

## ۴. موارد باز / BLOCKED / NOT TESTED

- ارسال واقعی تلگرام/بله، آپلود واقعی رسانه در کانال، تحویل واقعی ایمیل/SMTP و محدودیت نرخ واقعی سرویس‌ها: **BLOCKED** بدون توکن/گیرنده/کانال واقعی.
- پرداخت/Checkout واقعی، کرون/Action Scheduler روی هاست واقعی و Uninstall روی داده Production: **NOT TESTED** (نیازمند مجوز و پشتیبان مالک).
- مجوز فایل‌ها/WAF/TLS/پیکربندی وب‌سرور، لاگ‌های API/CDN شخص ثالث، سیاست نگهداری/backup و بازبینی امنیتی مستقل: **NOT TESTED** و در دامنه این افزونه نیست.
- ماتریس حداقل نسخه‌ها (PHP 8.0، WordPress 6.0، WooCommerce 8.0) و مرورگر/دسترس‌پذیری غیر Chromium: **NOT TESTED** (در محدودیت‌های نسخه ثبت شده است).

## ۵. ریسک‌های باقی‌مانده

- اگر `AUTH_KEY` یا `wp-config.php` لو برود، توکن‌های ذخیره‌شده قابل رمزگشایی هستند؛ این محدودیت طراحی رمزنگاری محلی است.
- Redaction توکن در خطاهای Transport/HTTP تست شده اما لاگ‌های طرف سرویس API یا پروکسی خارج از کنترل افزونه است.
- Audit/اعلان‌ها ممکن است ایمیل گیرنده یا شناسه چت را نگه دارند؛ مدیر سایت باید دسترسی دیتابیس و سیاست نگهداری داده را کنترل کند.
- این بازبینی جای تست نفوذ مستقل و ارزیابی انطباق حقوقی/حفظ حریم خصوصی را نمی‌گیرد.
