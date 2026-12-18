# گزارش فاز ۹ — گرافیک، رابط و تجربه کاربری

- **تاریخ:** 2026-12-18
- **شاخه کاری:** `main`
- **نسخه افزونه / اسکیما:** `1.14.0` / `1.13.0` (تغییر فقط UI؛ اسکیما بدون تغییر)
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy، tag، ارسال واقعی به کانال/ایمیل، تغییر تنظیمات سرور/دیتابیس Production یا دست‌زدن به `dist/` و گزارش‌های تاریخی `docs/PHASE-*-REPORT.md`.
- **کامیت‌های کد/تست/سند:** `feat(ui)` استایل و سیستم طراحی، `feat(admin)` مارک‌آپ/تعامل و نسخه `1.14.0`، `test(ui)` تست‌های واحد/یکپارچه/مرورگر، و `docs(ui)` مستندات/گزارش این فاز.

## ۱. اهداف فاز و وضعیت

| هدف فاز ۹ | اقدام انجام‌شده | نتیجه |
|---|---|---|
| سیستم طراحی با توکن رنگ/فاصله/تایپوگرافی | بازنویسی `assets/admin.css` با توکن‌های `--osh-*` برای رنگ، فاصله، تایپوگرافی، شعاع، سایه، کنترل و فوکوس | PASS |
| کامپوننت‌های مشترک و حذف استایل پراکنده/inline | کامپوننت‌های `.osh-state`، `.osh-empty`، `.osh-skeleton`، `.osh-spinner`، `.osh-notice`، `.osh-progress`، `.osh-picker-status`؛ حذف کامل `style=`، `onclick=`، `onsubmit=` و `<script>` از `omniseller-hub.php` | PASS |
| RTL کامل و ریسپانسیو موبایل/تبلت/دسکتاپ | ویژگی‌های منطقی CSS، نقاط شکست `1100/960/700/340px`، جدول‌های کارتی موبایل، اسکرول تب‌ها؛ تأیید بدون سرریز افقی در ۱۲۸۰px و ۳۹۰px | PASS |
| حالت تیره | پالت کامل تیره با `prefers-color-scheme` + انتخاب دستی `data-osh-theme` با ذخیره `localStorage`؛ افزودن `osh-admin-page` از طریق فیلتر `admin_body_class` | PASS محلی |
| حالت خالی/لودینگ/خطا/موفقیت برای لیست‌ها و فرم‌ها | ۲۳ ردیف خالی جدول با `.osh-empty`، وضعیت خالی راهنما و هزینه قیمت، اسکلت/نتیجه/خطای انتخابگر محصول، `aria-busy`/اسپینر ارسال فرم، پیام‌های `role=status/alert`، پنل هشدار ووکامرس با `.osh-state.is-warning` | PASS |
| دسترس‌پذیری تا حد WCAG AA | لینک پرش به محتوا، `<main id="osh-main-content" tabindex="-1">`، `aria-current="page"`، `aria-pressed`، `aria-live`، `aria-label` کنترل‌های بدون برچسب، `:focus-visible`، احترام به reduced-motion/forced-colors، حذف هندلرهای inline | PASS تا حد آزمون محلی؛ بازبینی کامل WCAG/صفحه‌خوان NOT TESTED |
| یکدست‌سازی متن‌های فارسی | همه پیام‌ها/برچسب‌های جدید فارسی؛ حفظ متن‌های موجود مثل «محصول پیدا نشد»، «عملیات اخیر»، «اتصال تلگرام»، «اتصال بله»، «کاتالوگ محصولات» و برچسب‌های گزارش‌ها | PASS |
| خروجی `UI-REVIEW.md` + اسکرین‌شات قبل/بعد | ایجاد `omniseller-hub/docs/UI-REVIEW.md`، اسکریپت `tests/browser/capture-ui.mjs` و ۱۲ تصویر PNG در `docs/ui-screenshots/` | PASS |

## ۲. تغییرات اصلی کد

### الف) طراحی و CSS (`omniseller-hub/assets/admin.css`)

- توکن‌های روشن/تیره در `:root` و `:root[data-osh-theme="dark"]` همراه با `@media (prefers-color-scheme: dark)` و `color-scheme`.
- استایل‌های مشترک حالت‌ها، جدول‌های کارتی موبایل، `progress`، SVG میله‌های نمودار، `select`/`input` فشرده، پیام‌ها، لینک پرش، `.osh-sr-only`، `:focus-visible`، `prefers-reduced-motion` و `forced-colors`.
- حفظ دقیق محدودیت‌های فاز ۸: سه `@font-face` با وزن‌های ۴۰۰/۶۰۰/۷۰۰ (بدون وزن ۵۰۰ یا فایل Medium)، لوگوی `rgb(14, 58, 79)`، کارت آماری بدون `background-image`، شعاع پنل `10px` و کارت‌های آماری دوستونه در موبایل.

### ب) مارک‌آپ و تعامل (`omniseller-hub/omniseller-hub.php` و `assets/admin.js`)

- افزودن فیلتر `admin_body_class` و متد `adminBodyClass()` برای اعمال `osh-admin-page` فقط در صفحات افزونه.
- پوسته صفحه: لینک پرش به محتوا، `<main>`, دکمه تغییر حالت تیره/روشن با `aria-pressed` و برچسب فارسی، `aria-current` روی زیرتب فعال.
- پیام‌ها: افزودن `role="alert"/"status"` و `aria-live` با حفظ کلاس‌های `osh-notice error/success` و escape موجود.
- حذف هندلرهای inline: تأییدیه‌های قیمت و حذف/بازگردانی قالب به `data-osh-confirm` و مدیریت متمرکز در `admin.js` (با توقف انتشار رویداد در لغو).
- جایگزینی عرض/ارتفاع inline: پیشرفت همگام‌سازی با `<progress class="osh-progress" max="100">`، میله‌های نمودار گزارش با SVG بدون استایل inline، فیلد تطبیق با `.osh-input-compact`.
- انتقال اسکریپت inline راهنما به `admin.js` همراه با فیلتر زنده، شمارش نتیجه و حالت خالی `#osh-empty`.
- افزودن برچسب/`aria-label` فارسی به فیلترهای انبار، تاریخچه تطبیق (نتیجه/شناسه/کانال/وضعیت/دسته) و جست‌وجوی محصول؛ ۲۳ ردیف خالی جدول به کامپوننت مشترک `.osh-empty.is-compact` تبدیل شد.
- مدیریت ارسال فرم‌ها در `admin.js`: `aria-busy`، اسپینر، جلوگیری از ارسال دوباره با `data-osh-submitting`؛ دکمه ارسال‌شده غیرفعال نمی‌شود تا مقدار `name="phase"` حفظ شود.
- انتخابگر محصول: وضعیت `osh-picker-status` با اسکلت لودینگ، پیام موفقیت/خالی/خطا و `aria-busy` روی `select`؛ در خطا گزینه‌های قبلی حفظ می‌شوند.
- نسخه افزونه به `1.14.0` در هدر، `OSH_VERSION`، `Stable tag` و Changelog به‌روزرسانی شد؛ `OSH_Upgrades::VERSION` روی `1.13.0` ثابت ماند.

## ۳. اسکرین‌شات‌ها و گزارش UI

- گزارش کامل قبل/بعد، جدول تغییرات و محدودیت‌ها: `omniseller-hub/docs/UI-REVIEW.md`.
- قبل: `omniseller-hub/docs/ui-screenshots/before-*.png` (دسکتاپ داشبورد/قیمت/همگام‌سازی/گزارش، موبایل قیمت، تیره داشبورد).
- بعد: `omniseller-hub/docs/ui-screenshots/after-*.png` (همان ۶ نما).
- بازتولید: `ADMIN_USER=... ADMIN_PASS=... node omniseller-hub/tests/browser/capture-ui.mjs http://127.0.0.1:8097 omniseller-hub/docs/ui-screenshots after`.
- تصویر `before-dark-dashboard.png` عملاً با نسخه روشن یکسان است چون قبل از فاز ۹ نه کلاس بدنه اعمال می‌شد و نه پالت تیره‌ای وجود داشت.

## ۴. تست‌ها و مستندات

- `tests/phpunit/unit/UiDesignSystemTest.php`: توکن‌ها، پالت تیره، کامپوننت‌های حالت، قواعد RTL/ریسپانسیو/reduced-motion/forced-colors، نبود استایل/هندلر/اسکریپت inline و نشانگرهای رفتاری `admin.js`.
- `tests/phpunit/integration/UiRenderingTest.php`: رندر واقعی صفحه راهنما، لینک پرش، `<main>`, `dir="rtl"`، دکمه تم، حالت خالی، نبود `style`/`on*`/`<script>` و نقش‌های `status`/`alert` با `aria-live` و escape.
- `omniseller-hub/tests/browser/cdp-smoke.mjs`: افزودن بررسی‌های پرش به محتوا/landmark/`aria-current`/صفر بودن inline، تغییر و ماندگاری حالت تیره، جست‌وجوی راهنما و حالت خالی، و لودینگ/نتیجه انتخابگر محصول.
- `omniseller-hub/tests/browser/capture-ui.mjs`: اسکریپت عکس‌برداری قبل/بعد با CDP.
- مستندات `docs/UI-REVIEW.md`، `docs/KNOWN_LIMITATIONS.md`، `docs/TESTING.md`، `docs/TEST_COVERAGE.md` و `readme.txt` به‌روزرسانی شدند؛ `docs/SECURITY_AUDIT.md` و گزارش‌های تاریخی دست‌نخورده ماندند.

## ۵. شواهد تست نهایی (اجرای محلی)

| بررسی | نتیجه واقعی |
|---|---|
| `bash bin/lint.sh` (syntax PHP/JS + PHPCS متمرکز) | **PASS — ۲۰/۲۰** |
| PHPStan سطح ۵ با `phpVersion: 80000` | **PASS — ۰ خطا** (هشدار محیطی بارگذاری turbo extension در Termux) |
| Parser نحو PHP 8.0 روی فایل‌های PHP افزونه/تست | **PASS — ۸۰ فایل، ۰ خطا** |
| PHPUnit unit | **PASS — ۳۳ تست، ۲۹۶ assertion** |
| PHPUnit integration (PHP 8.5.13 / WP 7.2 / WC 11.3.2 / `osh_phpunit_test`) | **PASS — ۳۱ تست، ۴۰۳ assertion** |
| تست‌های واحد قدیمی | **PASS — ۵ فایل، ۰ شکست** |
| مجموعه‌های یکپارچه WP-CLI (HPOS فعال) | **PASS — ۳۰ مجموعه، ۶۰۰ بررسی، ۰ شکست** |
| Browser Chromium/CDP روی سایت محلی | **PASS — ۵۶/۵۶ بررسی** (۱ گروه شرطی SKIP: کاتالوگ کمتر از دو صفحه)، بدون خطای PHP/JS/شبکه |
| اسکرین‌شات قبل/بعد | **PASS — ۱۲ تصویر PNG** در `omniseller-hub/docs/ui-screenshots/` |
| `bash bin/build-plugin.sh` | **PASS — `build/omniseller-hub-1.14.0.zip`، ۲۹ فایل Runtime، ۳۳۷٬۲۳۴ بایت، SHA-256: `bed64c1a5eb564cfba9a71ead2bf3445501d004914526810dedf0e7482beb25e`** |

## ۶. موارد BLOCKED / NOT TESTED (صادقانه)

- **بازبینی کامل WCAG AA:** ابزار خودکار (axe/Lighthouse)، صفحه‌خوان واقعی، پیمایش کامل کیبورد در همه مسیرها، بزرگ‌نمایی ۲۰۰٪، کنتراست‌سنجی ابزارمحور همه ترکیب‌های رنگی و مرورگرهای غیر Chromium **NOT TESTED** است.
- **محیط واقعی کاربر:** دستگاه‌های واقعی موبایل/تبلت، فونت‌های سیستمی متفاوت، Admin Color Schemes شخصی‌سازی‌شده وردپرس، افزونه‌های شخص ثالث که CSS تزریق می‌کنند و چاپ **NOT TESTED** است.
- **شبکه و خطای واقعی:** حالت‌های لودینگ/خطای انتخابگر محصول و ارسال فرم با AJAX/مرورگر محلی بررسی شدند؛ قطعی واقعی شبکه، تأخیر بالا، خطای ۵۰۰ سرور واقعی و بازیابی پس از آن **NOT TESTED** است.
- **سرویس‌های زنده و زیرساخت:** ارسال واقعی تلگرام/بله، Rate limit واقعی، SMTP/تحویل ایمیل واقعی، Checkout/پرداخت واقعی، Cron/Action Scheduler روی هاست واقعی، مجوز فایل‌ها/TLS/WAF/پیکربندی سرور، Uninstall روی Production، مهاجرت HPOS↔Legacy و تست نفوذ مستقل **BLOCKED/NOT TESTED** هستند.
- **نسخه‌های حداقل:** اجرای واقعی روی PHP 8.0، WordPress 6.0 و WooCommerce 8.0 **NOT TESTED** است؛ تحلیل/Parser PHP 8.0 و اجرای محلی نسخه‌های بالاتر انجام شد.
- **CI و انتشار:** هیچ push، Deploy، Tag یا Release انجام نشد؛ اجرای واقعی GitHub Actions پس از push **NOT TESTED** است و `dist/` و اسناد تاریخی دست‌نخورده ماندند.

## ۷. معیارهای پذیرش فاز ۹

- [x] سیستم طراحی با توکن‌های رنگ/فاصله/تایپوگرافی و کامپوننت‌های مشترک ساخته شد و استایل‌های inline از مارک‌آپ حذف شدند.
- [x] RTL کامل، ریسپانسیو موبایل/تبلت/دسکتاپ و حالت تیره پیاده و در مرورگر بررسی شد.
- [x] حالت‌های خالی/لودینگ/خطا/موفقیت برای لیست‌ها، جست‌وجو، فرم‌ها و پیام‌ها اضافه شد.
- [x] دسترس‌پذیری پایه (کنتراست پالت، فوکوس، aria، landmark، پرش به محتوا) اضافه شد؛ محدودیت‌های آزمون صادقانه ثبت شد.
- [x] متن‌ها/پیام‌های جدید فارسی یکدست شدند و متن‌های تستی موجود حفظ شدند.
- [x] `UI-REVIEW.md` و اسکرین‌شات‌های قبل/بعد تولید و مستندات/تست‌ها به‌روزرسانی شدند.
