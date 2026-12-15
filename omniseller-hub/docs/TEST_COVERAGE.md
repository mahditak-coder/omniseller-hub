# پوشش تست OmniSeller Hub

تاریخ: ۱۵ دسامبر ۲۰۲۶ · نسخه: 1.9.0 · مبنای ثبت‌شده قبلی: `2f0bcb9`

آخرین اجرای محلی روی نصب دورانداختنی `runtime/ci-repro` (WordPress 7.2، WooCommerce 11.3.2، PHP 8.5.13، MariaDB 13.1.2، HPOS فعال): **PASS**.

## شمارش

| لایه | Phase 6 | Phase 7A (فعلی) |
|---|---|---|
| Lint همه فایل‌های PHP (۳۵ فایل) | PASS | **PASS** |
| JS syntax (۲ فایل: `admin.js`، `cdp-smoke.mjs`) | PASS | **PASS** |
| تست‌های واحد (۴ فایل) | ۷۵ | **۷۵ بررسی** |
| تست‌های یکپارچه داخل مخزن | ۱۹۸ در ۱۴ مجموعه | **۲۵۹ بررسی در ۱۵ مجموعه** |
| تست مرورگر Chromium/CDP | ۲۷ | **۲۸ بررسی PASS + ۱ گروه شرطی SKIP** |
| مجموع بررسی‌های قابل اجرای خودکار (بدون Lint/JS) | ۳۰۰ | **۳۶۲** (۷۵ + ۲۵۹ + ۲۸) |

یک گروه شرطی تست مرورگر «ماندگاری انتخاب گروهی» در نصب دورانداختنی به دلیل وجود کمتر از دو صفحه محصول در کاتالوگ SKIP شد. اعداد یکپارچه از اجرای محلی به دست آمده‌اند؛ در CI نسخه‌ها و داده متفاوت‌اند و خروجی واقعی همان اجرا ملاک است.

## ماتریس پوشش

| حوزه | تست | وضعیت |
|---|---|---|
| فعال‌سازی و ساخت ۱۶ جدول | `test-activation.php` | PASS (۲۲/۲۲) |
| موتور InnoDB برای موجودی | `test-activation.php` | PASS |
| نسخه و checkpoint دیتابیس | `test-activation.php`, `test-upgrade.php` | PASS |
| ارتقای Idempotent، جلوگیری از نزول و Upgrade از checkpoint نسخه ۱.۶.۰ | `test-upgrade.php` | PASS (۱۱/۱۱) |
| منطقه زمانی، زمان‌بندی پایان/لغو/ویرایش، بازار و اولویت قیمت | `test-phase1.php` | PASS (۲۱/۲۱) |
| سفارش دستی Canonical، منبع سفارش، وضعیت کانال و Semantics موجودی | `test-phase2.php` | PASS (۱۹/۱۹) |
| Operation Center، Correlation/Actor، Unknown و تطبیق | `test-phase3.php` | PASS (۲۰/۲۰) |
| Capabilityهای Connector، Sync پیام تلگرام، Dedupe، Idempotency و Unknown | `test-phase4.php` | PASS (۱۸/۱۸) |
| کاتالوگ، انتخاب گروهی، Variation و قیمت کانال/کمپین | `test-phase5.php` | PASS (۱۶/۱۶) |
| Partial SKU، Workspace محصول، عملیات محصول و کمپین Variation | `test-phase6.php` | PASS (۱۱/۱۱) |
| **تست دسترسی تلگرام با HTTP جعلی** (getMe/getChat/getChatMember، کانال/گروه/Restricted، حذف توکن از خطا) | `test-phase7a.php` | PASS (نوشته‌شده در ۵۹ بررسی Phase 7A) |
| **خطای مبهم HTTP** (5xx/Timeout → unknown بدون Retry، Enqueue تکراری مسدود، 429 با زمان Retry، 400 failed) | `test-phase7a.php` | PASS |
| **مالکیت صریح قیمت کانال** (Apply کمپین/قاعده، Preview، Undo Guard، نمایش Workspace) | `test-phase7a.php` + `phase1/5/6` | PASS |
| **Backfill و Migration 1.9.0** (Schema قدیمی، کمپین/قاعده/دستی، ارجاع کمپین منقضی، Job قدیمی 5xx/429، Idempotency) | `test-phase7a.php` | PASS (۵۹/۵۹ کل مجموعه) |
| **پایان کمپین** (بازمحاسبه قاعده فعال، بازگردانی دستی، تغییر بیرونی، نبود تاریخچه، تکرار Idempotent) | `test-phase7a.php` | PASS |
| **اعلان واقعی ایمیل** (موفق/ناموفق/WP_Error/گیرنده نامعتبر، Audit، UI و ردیف قدیمی بدون وضعیت) | `test-phase7a.php` | PASS |
| قیمت‌گذاری و اولویت قوانین | `test-pricing.php` (واحد) | PASS |
| محاسبات قیمت ارز | `test-pricing.php` (واحد) | PASS |
| Batch و Job Queue | `test-queue.php` | PASS (۱۲/۱۲) |
| Retry، Backoff و Dead Letter | `test-queue.php` | PASS |
| رزرو و آزادسازی موجودی | `test-reservations.php` | PASS (۵/۵) |
| تخصیص موجودی کانال | `test-allocations.php` | PASS (۱۱/۱۱) |
| سفارش ووکامرس، لغو، بازپرداخت جزئی و Marhooi | `test-orders.php` | PASS (۱۱/۱۱) |
| HPOS | `test-orders.php` (اجبار فعال بودن) | **HPOS فعال: PASS · HPOS غیرفعال: NOT TESTED (Release Gate طبق ADR-011)** |
| Uninstall و حفظ داده | `test-uninstall.php` | PASS (۷/۷) (فقط سیاست و فهرست؛ حذف واقعی اجرا نمی‌شود) |
| کنترل Nonce و دسترسی، Guard، رمزنگاری، صفحه‌بندی | `test-security.php` | PASS (۱۶/۱۶) |
| رابط کاربری، RTL، موبایل، فونت، نشت CSS، اتوماسیون/کانال‌ها | `tests/browser/cdp-smoke.mjs` | PASS (۲۸/۲۸؛ ۱ SKIP شرطی) |
| ارسال زنده تلگرام | — | **BLOCKED (توکن/دسترسی)** |
| اتصال بله | — | **NOT IMPLEMENTED (فقط Feasibility)** |
| پذیرش ترب | — | **NOT TESTED (خارج از Scope v1)** |
| مقیاس ۱۰ هزار محصول | — | **NOT TESTED** |
| بازبینی امنیتی مستقل | — | **NOT TESTED** |
| Standards وردپرس (PHPCS/WPCS) | — | **NOT TESTED (ابزار نصب نشده)** |
| Action Scheduler روی میزبان واقعی | — | **NOT TESTED** |
| تحویل واقعی ایمیل به صندوق ورودی | — | **NOT TESTED (فقط Mock `wp_mail`)** |
| Fixture واقعی نسخه‌های منتشرشده قدیمی | — | **NOT TESTED (فقط شبیه‌سازی)** |

## چه چیزی پوشش داده نمی‌شود

- ارسال واقعی شبکه‌ای به کانال‌ها و Telegram API (فقط HTTP جعلی؛ به‌عنوان تست واقعی کانال معرفی نمی‌شود).
- تحویل واقعی ایمیل و رفتار SMTP میزبان (فقط `wp_mail` با فیلتر `pre_wp_mail` Mock شده است).
- HPOS غیرفعال و مهاجرت داده بین دو حالت.
- حذف واقعی داده در Uninstall (عمداً؛ مخرب است و فقط فهرست و سیاست بررسی می‌شود).
- هم‌زمانی واقعی چند پردازش/میزبان در مجموعه داخلی.
- درگاه پرداخت واقعی و چرخه کامل Checkout.
- داده واقعی نسخه‌های منتشرشده قبلی برای ارتقا.
- گزارش‌های سود/ارزش انبار و گزارش‌های تحلیلی Phase 7B (قابلیت وجود ندارد/آغاز نشده).

جزئیات بیشتر در `KNOWN_LIMITATIONS.md` و `docs/PHASE-7A-REPORT.md`.
