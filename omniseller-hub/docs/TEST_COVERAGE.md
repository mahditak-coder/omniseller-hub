# پوشش تست OmniSeller Hub

## به‌روزرسانی تکمیل — ۱۶ دسامبر ۲۰۲۶ (نسخه 1.11.0)

اجرای محلی روی `runtime/ci-repro` (PHP 8.5.13، WordPress 7.2، WooCommerce 11.3.2، MariaDB):

| لایه | نتیجه |
|---|---|
| Lint PHP همه فایل‌ها | PASS |
| Unit tests | ۵ فایل / ۹۵ بررسی PASS |
| Integration (HPOS فعال) | ۲۶ مجموعه / ۵۴۴ بررسی PASS |
| Integration (HPOS غیرفعال/Legacy با `OSH_EXPECT_LEGACY_ORDERS=1`) | ۲۶ مجموعه / ۵۴۴ بررسی PASS |
| Browser Chromium/CDP | ۵۰/۵۰ بررسی PASS بدون خطای PHP/JS/شبکه |
| Uninstall مخرب + بازگردانی پشتیبان روی نصب دورانداختنی | PASS (۱۹ جدول و همه گزینه/Transient/Meta/Action پاک شد؛ بازگردانی کامل دامپ) |
| نصب تمیز از ZIP روی سایت با اسکیمای حذف‌شده | PASS (فعال 1.11.0 + ۱۹ جدول + ۴ قالب سیستمی + پیش‌فرض ۱/۱ + ۳ کانال؛ ۱۵۵/۱۵۵ بررسی چرخه عمر) |
| CI (GitHub Actions) | روی هر Push اجرا می‌شود: PHP 8.1/8.3 lint+unit و WordPress integration + Chromium browser؛ نتایج در صفحه Actions و `PROJECT_TEST_MATRIX.md` ثبت می‌شود |
| ساده‌سازی UX (منوی ۶ بخشی، حذف بازار/ارز، پیش‌نمایش اجباری، ویزارد کمپین) | ۲۰۲۶-۱۲-۱۶ — واحد ۹۵/۹۵، یکپارچه ۵۰۶/۵۰۶ در هر دو حالت HPOS، مرورگر ۴۷/۴۷، ۱۳ صفحه HTTP 200 بدون هشدار |
| عکس و ویدیوی محصول + رفع خطای انتشار SVG | ۲۰۲۶-۱۲-۱۷ — مجموعه جدید `test-media.php`؛ یکپارچه ۲۶ مجموعه / ۵۴۴ بررسی در هر دو حالت HPOS، مرورگر QA ۵۰/۵۰، لینت ۵۱ فایل PHP بدون خطا؛ تست‌های HTTP جعلی و بدون ارسال زنده |

بخش زیر سابقه Phase 7B است (اعداد جدول «شمارش» مربوط به آن تاریخ است)؛ ردیف‌های ماتریس پوشش که با اجرای تکمیل تغییر کرده‌اند به‌روزرسانی شده‌اند.

---

تاریخ: ۱۵ دسامبر ۲۰۲۶ · نسخه: 1.9.0 · Phase 7B (سابقه) · مبنای ثبت‌شده قبلی: Phase 7A (`0e30b03`)

آخرین اجرای محلی روی نصب دورانداختنی `runtime/ci-repro` (WordPress 7.2، WooCommerce 11.3.2، PHP 8.5.13، MariaDB 13.1.2، HPOS فعال): **PASS**. CI run `49595221487` روی Commit `07e4ef2b51300ffcca349ea54d67823f947b8dbf` نیز در هر سه Job **PASS** شد.

## شمارش

| لایه | Phase 6 | Phase 7A | Phase 7B (فعلی) |
|---|---|---|---|
| Lint همه فایل‌های PHP | PASS | PASS (۳۵ فایل) | **PASS (۳۸ فایل)** |
| JS syntax (`admin.js`، `cdp-smoke.mjs`) | PASS | PASS (۲ فایل) | **PASS (۲ فایل)** |
| تست‌های واحد | ۷۵ | ۷۵ بررسی (۴ فایل) | **۱۰۴ بررسی (۵ فایل؛ شامل `test-reports.php` ۲۹)** |
| تست‌های یکپارچه داخل مخزن | ۱۹۸ در ۱۴ مجموعه | ۲۵۹ بررسی در ۱۵ مجموعه | **۳۰۷ بررسی در ۱۶ مجموعه** |
| تست مرورگر Chromium/CDP | ۲۷ | ۲۸ بررسی PASS + ۱ گروه شرطی SKIP | **۳۰ بررسی PASS + ۱ گروه شرطی SKIP** |
| مجموع بررسی‌های قابل اجرای خودکار (بدون Lint/JS) | ۳۰۰ | ۳۶۲ | **۴۴۱** (۱۰۴ + ۳۰۷ + ۳۰) |

یک گروه شرطی تست مرورگر «ماندگاری انتخاب گروهی» در نصب دورانداختنی به دلیل وجود کمتر از دو صفحه محصول در کاتالوگ SKIP شد. اعداد یکپارچه از اجرای محلی به دست آمده‌اند؛ در CI نسخه‌ها و داده متفاوت‌اند و خروجی واقعی همان اجرا ملاک است.

جزئیات هر ۱۶ مجموعه محلی: activation 22، upgrade 11، phase1 21، phase2 19، phase3 20، phase4 18، phase5 16، phase6 11، phase7a 59، phase7b 48، reservations 5، allocations 11، queue 12، orders 11، security 16، uninstall 7.

## ماتریس پوشش

| حوزه | تست | وضعیت |
|---|---|---|
| فعال‌سازی و ساخت ۱۹ جدول | `test-activation.php` | PASS (۲۴/۲۴) |
| موتور InnoDB برای موجودی | `test-activation.php` | PASS |
| نسخه و checkpoint دیتابیس | `test-activation.php`, `test-upgrade.php` | PASS |
| ارتقای Idempotent، جلوگیری از نزول و Upgrade از checkpoint نسخه ۱.۶.۰ | `test-upgrade.php` | PASS (۱۱/۱۱) |
| منطقه زمانی، زمان‌بندی پایان/لغو/ویرایش، بازار و اولویت قیمت | `test-phase1.php` | PASS (۲۱/۲۱) |
| سفارش دستی Canonical، منبع سفارش، وضعیت کانال و Semantics موجودی | `test-phase2.php` | PASS (۱۹/۱۹) |
| Operation Center، Correlation/Actor، Unknown و تطبیق | `test-phase3.php` | PASS (۲۰/۲۰) |
| Capabilityهای Connector، Sync پیام تلگرام، Dedupe، Idempotency و Unknown | `test-phase4.php` | PASS (۱۸/۱۸) |
| کاتالوگ، انتخاب گروهی، Variation و قیمت کانال/کمپین | `test-phase5.php` | PASS (۱۶/۱۶) |
| Partial SKU، Workspace محصول، عملیات محصول و کمپین Variation | `test-phase6.php` | PASS (۱۱/۱۱) |
| **تست دسترسی تلگرام با HTTP جعلی** (getMe/getChat/getChatMember، کانال/گروه/Restricted، حذف توکن از خطا) | `test-phase7a.php` | PASS (۵۹/۵۹ کل مجموعه) |
| **خطای مبهم HTTP** (5xx/Timeout → unknown بدون Retry، Enqueue تکراری مسدود، 429 با زمان Retry، 400 failed) | `test-phase7a.php` | PASS |
| **مالکیت صریح قیمت کانال** (Apply کمپین/قاعده، Preview، Undo Guard، نمایش Workspace) | `test-phase7a.php` + `phase1/5/6` | PASS |
| **Backfill و Migration 1.9.0** (Schema قدیمی، کمپین/قاعده/دستی، ارجاع کمپین منقضی، Job قدیمی 5xx/429، Idempotency) | `test-phase7a.php` | PASS |
| **پایان کمپین** (بازمحاسبه قاعده فعال، بازگردانی دستی، تغییر خارجی، نبود تاریخچه، تکرار Idempotent) | `test-phase7a.php` | PASS |
| **اعلان واقعی ایمیل و نگاشت صادقانه وضعیت** (attempted/accepted/failed/confirmed/unknown، Audit، UI، ردیف قدیمی) | `test-phase7a.php` + `test-reports.php` + `test-phase7b.php` | PASS |
| **گزارش فروش Canonical WooCommerce** (مرز روز محلی/UTC، DST، وضعیت‌های شامل/خارج، ناخالص/بازپرداخت/خالص، ارزها، HPOS فعال، صفحه‌بندی ۱۰۱ سفارش، سقف ۱۰۰ صفحه/`truncated`، Dedupe) | `test-phase7b.php` + `test-reports.php` | PASS (۴۸/۴۸ کل Phase 7B) |
| **اعتبارسنجی و ایمنی گزارش** (تاریخ نامعتبر، سقف ۳۶۶ روز، کانال خصمانه، Escape، خطای Query پاک‌سازی‌شده، پاسخ بدون `max_num_pages`، ۴۰۳ برای Subscriber) | `test-phase7b.php` + `test-reports.php` | PASS |
| **چرخه کمپین** (running/ended، applied/undone/skipped/failed، مالکیت، شاهد پایان، Unresolved، تاریخچه ناشناخته، ناسازگاری Audit restored/applied، فیلتر کانال، سقف ردیف، حفظ شاهد قدیمی در >۱۰۰۰ Audit، `campaign_failed`) | `test-phase7b.php` + `test-reports.php` | PASS |
| **اعلان‌های Phase 7B** (attempted پیش از wp_mail، accepted فقط با true، failed با خطای پاک‌سازی‌شده، محدودیت ۲۰۰ ردیف، نگاشت legacy) | `test-phase7b.php` + `test-phase7a.php` + `test-reports.php` | PASS |
| قیمت‌گذاری و اولویت قوانین | `test-pricing.php` (واحد) | PASS |
| محاسبات قیمت ارز | `test-pricing.php` (واحد) | PASS |
| Batch و Job Queue | `test-queue.php` | PASS (۱۲/۱۲) |
| Retry، Backoff و Dead Letter | `test-queue.php` | PASS |
| رزرو و آزادسازی موجودی | `test-reservations.php` | PASS (۵/۵) |
| تخصیص موجودی کانال | `test-allocations.php` | PASS (۱۱/۱۱) |
| سفارش ووکامرس، لغو، بازپرداخت جزئی و Marhooi | `test-orders.php` | PASS (۱۱/۱۱) |
| HPOS | `test-orders.php`, `test-phase2.php`, `test-phase7b.php` + همه مجموعه‌ها | **HPOS فعال: PASS · HPOS غیرفعال/Legacy: PASS (هر دو ۲۵ مجموعه / ۵۰۶ بررسی؛ مهاجرت بین حالت‌ها NOT TESTED)** |
| Uninstall و حفظ داده | `test-uninstall.php` + اجرای دورانداختنی مستند | PASS (۱۴/۱۴ + اجرای واقعی حذف با Opt-in روی DB دورانداختنی و بازگردانی کامل پشتیبان) |
| کنترل Nonce و دسترسی، Guard، رمزنگاری، صفحه‌بندی | `test-security.php` | PASS (۱۵/۱۵) |
| بله: ثبت Connector، ذخیره رمزنگاری‌شده، آزمایش اتصال، انتشار/ویرایش، قیمت مستقل و پاک‌سازی کانال منسوخ | `test-bale.php` | PASS (۳۰/۳۰ با HTTP جعلی) |
| قالب‌های انتشار: چهار قالب پیشنهادی، پیش‌فرض مستقل، رندر داده واقعی، حذف خط خالی، متغیر ناشناخته، محدودیت ۱۰۲۴/۴۰۹۶، انتخاب قالب و متن یک محصول، بازگردانی | `test-templates.php` | PASS (۳۶/۳۶) |
| انتساب منبع: لینک دقیق محصول با UTM، پذیرش فقط تلگرام/بله، Session/Cookie، سفارش HPOS/کلاسیک، عدم بازنویسی، ثبت زودهنگام هوک و گزارش تفکیک‌شده | `test-tracking.php` | PASS (۲۵/۲۵) |
| رابط کاربری، RTL، موبایل، فونت، نشت CSS، اتوماسیون/کانال‌ها/قالب‌ها/گزارش‌ها و کوکی منبع | `tests/browser/cdp-smoke.mjs` | PASS (۴۷/۴۷ در اجرای ساده‌سازی UX؛ بدون SKIP) |
| اعتبارسنجی قیمت/کمپین/CSV/تنظیمات Uninstall و هندلرهای واقعی | `test-completion.php` | PASS (۴۷/۴۷) |
| ارسال زنده تلگرام | — | **BLOCKED (توکن/دسترسی)** |
| تحویل زنده بله | — | **BLOCKED (توکن/دسترسی)** |
| مقیاس ۱۰ هزار محصول / ۱۰٬۰۰۰ سفارش گزارش | — | **NOT TESTED (کران منطقی تست شده؛ بنچمارک بار واقعی انجام نشده)** |
| بازبینی امنیتی مستقل | — | **NOT TESTED** |
| Standards وردپرس (PHPCS/WPCS) | — | **NOT TESTED (ابزار نصب نشده)** |
| Action Scheduler روی میزبان واقعی | — | **NOT TESTED** |
| تحویل واقعی ایمیل به صندوق ورودی | — | **NOT TESTED (فقط Mock `wp_mail`)** |
| Fixture واقعی نسخه‌های منتشرشده قدیمی | — | **NOT TESTED (فقط شبیه‌سازی)** |
| مرورگرهای غیر Chromium | — | **NOT TESTED** |
| Checkout و پرداخت واقعی | — | **NOT TESTED** |

## چه چیزی پوشش داده نمی‌شود

- ارسال واقعی شبکه‌ای به کانال‌ها و Telegram API (فقط HTTP جعلی؛ به‌عنوان تست واقعی کانال معرفی نمی‌شود).
- تحویل واقعی ایمیل و رفتار SMTP میزبان (فقط `wp_mail` با فیلتر `pre_wp_mail` Mock شده است)؛ هیچ شاهد تحویل واقعی وجود ندارد.
- مهاجرت داده بین HPOS فعال و Legacy/CPT و داده واقعی نسخه‌های قدیمی (هر دو حالت جداگانه تست شده‌اند).
- بنچمارک بار واقعی گزارش فروش در سقف ۱۰٬۰۰۰ سفارش/بازپرداخت و گزارش کمپین در حجم بالای Audit.
- حذف واقعی داده روی فروشگاه Production (فقط روی DB دورانداختنی با پشتیبان/بازگردانی اجرا شد).
- هم‌زمانی واقعی چند پردازش/میزبان در مجموعه داخلی.
- درگاه پرداخت واقعی و چرخه کامل Checkout.
- داده واقعی نسخه‌های منتشرشده قبلی برای ارتقا.
- گزارش‌های سود/ارزش انبار (قابلیت وجود ندارد) و شمارش کلیک/بازدید؛ فقط سفارش‌های منتسب‌شده به منبع ثبت‌شده گزارش می‌شوند.
- صحت انتساب در Checkout و پرداخت واقعی (فقط سفارش‌سازی واقعی WooCommerce با کوکی Session تست شده است).
- مرورگرهای غیر Chromium.

جزئیات بیشتر در `KNOWN_LIMITATIONS.md`، `docs/PHASE-7B-REPORT.md` و `docs/PHASE-7A-REPORT.md`.
