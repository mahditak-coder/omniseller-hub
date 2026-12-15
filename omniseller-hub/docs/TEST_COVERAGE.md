# پوشش تست OmniSeller Hub

تاریخ: ۱۴ دسامبر ۲۰۲۶ · نسخه: 1.3.32 · Commit مبنا: `3cb15b1`

## شمارش

| لایه | قبل از این مرحله | بعد از این مرحله |
|---|---|---|
| Lint همه فایل‌های PHP | PASS | PASS |
| تست‌های واحد (۴ فایل) | ۶۳ بررسی | **۷۵ بررسی** |
| تست مرورگر Chromium/CDP | ۲۴ بررسی | ۲۴ بررسی (بدون تغییر) |
| تست‌های یکپارچه داخل مخزن | ۰ | **۱۹۸ بررسی در ۱۴ مجموعه** |
| مجموع بررسی‌های قابل اجرا در مخزن | ۸۷ | **۳۰۰** |

اعداد یکپارچه از اجرای محلی روی کلون WordPress 7.2 / WooCommerce 11.3.2 به دست آمده است. در CI نسخه‌ها ممکن است متفاوت باشند و خروجی واقعی همان اجرا ملاک است.

## ماتریس پوشش

| حوزه | تست | وضعیت |
|---|---|---|
| فعال‌سازی و ساخت ۱۶ جدول | `test-activation.php` | PASS |
| موتور InnoDB برای موجودی | `test-activation.php` | PASS |
| نسخه و checkpoint دیتابیس | `test-activation.php`, `test-upgrade.php` | PASS |
| ارتقای idempotent و جلوگیری از نزول | `test-upgrade.php` | PASS |
| منطقه زمانی، زمان‌بندی پایان/لغو/ویرایش، بازار و اولویت قیمت | `test-phase1.php` | PASS (۲۱/۲۱) |
| سفارش دستی Canonical، منبع سفارش، وضعیت کانال و semantics موجودی | `test-phase2.php` | PASS (۱۹/۱۹) |
| Operation Center، Correlation/Actor، Unknown و تطبیق | `test-phase3.php` | PASS (۲۰/۲۰) |
| Capabilityهای Connector، Sync پیام تلگرام، Dedupe، Idempotency و Unknown | `test-phase4.php` | PASS (۱۸/۱۸) |
| کاتالوگ، انتخاب گروهی، Variation و قیمت کانال/کمپین | `test-phase5.php` | PASS (۱۶/۱۶) |
| Partial SKU، Workspace محصول، عملیات محصول و کمپین Variation | `test-phase6.php` | PASS (۱۱/۱۱) |
| قیمت‌گذاری و اولویت قوانین | `test-pricing.php` + `test-security.php` | PASS |
| محاسبات قیمت ارز | `test-pricing.php` | PASS |
| Batch و Job Queue | `test-queue.php` | PASS |
| Retry، Backoff و Dead Letter | `test-queue.php` | PASS |
| رزرو و آزادسازی موجودی | `test-reservations.php` | PASS |
| تخصیص موجودی کانال | `test-allocations.php` | PASS |
| سفارش ووکامرس | `test-orders.php` | PASS |
| لغو سفارش | `test-orders.php` | PASS |
| بازپرداخت جزئی و Marhooi | `test-orders.php` | PASS |
| HPOS | `test-orders.php` (اجبار فعال بودن) | PASS در محیط HPOS فعال · **HPOS غیرفعال: NOT TESTED (در برنامه سازگاری)** |
| Uninstall و حفظ داده | `test-uninstall.php` | PASS (فقط سیاست و فهرست؛ حذف واقعی اجرا نمی‌شود) |
| کنترل Nonce و دسترسی | `test-security.php` | PASS |
| اعتبارسنجی ورودی | `test-security.php` + تست‌های واحد | PASS |
| جلوگیری از عملیات تکراری Job | `test-security.php`, `test-queue.php` | PASS |
| صفحه‌بندی محصولات در مسیرهای حساس | `test-security.php` (بررسی source) | PASS |
| رفتار صف در خطا | `test-queue.php` | PASS |
| رابط کاربری، RTL، موبایل، فونت، نشت CSS | `tests/browser/cdp-smoke.mjs` | PASS |
| ارسال زنده تلگرام | — | BLOCKED (توکن) |
| اتصال بله | — | NOT IMPLEMENTED |
| پذیرش ترب | — | NOT TESTED |
| مقیاس ۱۰ هزار محصول | — | NOT TESTED |
| بازبینی امنیتی مستقل | — | NOT TESTED |
| Standards وردپرس (PHPCS/WPCS) | — | NOT TESTED (ابزار نصب نشده) |

## چه چیزی پوشش داده نمی‌شود

- ارسال واقعی شبکه‌ای به کانال‌ها (فقط HTTP جعلی در تست صف؛ به‌عنوان تست واقعی کانال معرفی نمی‌شود).
- حذف واقعی داده در Uninstall (عمداً؛ مخرب است و فقط فهرست و سیاست بررسی می‌شود).
- هم‌زمانی واقعی چند پردازش در مجموعه داخلی؛ قفل اتمیک به‌صورت رفتاری و ترتیبی تست شده است.
- درگاه پرداخت واقعی و چرخه Checkout کامل.
- درآمد/سود کانالی (قابلیت وجود ندارد).

جزئیات بیشتر در `KNOWN_LIMITATIONS.md`.
