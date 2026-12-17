# گزارش فاز ۱ — پاک‌سازی گیت و نسخه‌بندی

- **تاریخ:** 2026-12-17
- **شاخه کاری:** `main`
- **نسخه افزونه:** `1.11.1`
- **تگ نسخه:** `v1.11.1` (annotated، semver)
- **وضعیت:** انجام‌شده در محدوده مجاز محلی؛ بدون push، deploy یا تغییر سرور/تنظیمات remote.
- **تغییر کد افزونه:** هیچ تغییر کدی در این فاز انجام نشد؛ فقط عملیات git و به‌روزرسانی مستندات گزارش.

## ۱. وضعیت قبل از اجرای فاز

| مورد | مقدار |
|---|---|
| `main` | `3cb15b1` (`feat(ui): 1.3.32 - professional RTL design system, local Vazirmatn, catalog browser`) |
| HEAD (شاخه `feature/torob-removal-bale-support`) | `da246b8` (`docs: add phase 0 audit report`) |
| فاصله `main` تا HEAD | ۴۳ کامیت جلوتر (`main` ancestor HEAD)، ۰ کامیت `main`-only |
| شاخه‌های محلی | ۱۴ شاخه (۱۳ شاخه تاریخی/کاری + `main`) |
| مراجع remote | ۱۵ مرجع؛ `origin/main` روی `3cb15b1` و `origin/feature/torob-removal-bale-support` روی `9f9cc84` |
| تگ‌ها | هیچ تگی وجود نداشت |
| وضعیت working tree | پاک |

نکته: در AUDIT.md اولیه عدد ۴۲ کامیت برای `fc4c5e0` ثبت شده بود؛ با اضافه‌شدن کامیت گزارش فاز ۰ (`da246b8`)، فاصله واقعی در شروع فاز ۱ برابر ۴۳ کامیت بود.

## ۲. کارهای انجام‌شده

1. **همگام‌سازی `main`:** روی `main` رفتم و `feature/torob-removal-bale-support` را با `git merge --ff-only` ادغام کردم. `main` به `da246b8` رسید؛ همه ۴۳ کامیت تاریخی حفظ شدند و هیچ merge commit یا rebase مخربی ساخته نشد.
2. **حذف شاخه‌های محلی مرده/ادغام‌شده:** ۱۳ شاخه محلی زیر پس از تأیید ادغام در `main` حذف شدند:
   - `completion/production-readiness-2026-12-16`
   - `feature/test-infrastructure`
   - `feature/torob-removal-bale-support`
   - `phase-0-audit`
   - `phase-1-financial-safety`
   - `phase-2-inventory-orders`
   - `phase-3-operation-center`
   - `phase-4-channel-sync`
   - `phase-5-catalog-pricing`
   - `phase-6-product-workspace`
   - `phase-7a-safety-readiness`
   - `phase-7b-reports-notifications`
   - `remediation/rc-audit-2026-12-15`
   - شاخه `feature/torob-removal-bale-support` صرفاً چون upstream remote آن ۳ کامیت عقب‌تر بود با `git branch -D` حذف شد؛ اما طبق `git merge-base --is-ancestor` کاملاً در `main` ادغام شده بود و هیچ کامیتی از دست نرفت.
3. **تگ نسخه:** تگ annotated با نام `v1.11.1` روی آخرین commit `main` ساخته شد (`git tag -a v1.11.1 -m "Release 1.11.1"`). نسخه هدر افزونه، `OSH_VERSION` و `Stable tag` همگی `1.11.1` هستند؛ `OSH_Upgrades::VERSION` طبق الگوی checkpoint روی `1.11.0` مانده است.
4. **اصلاح توضیح گزارش فاز ۰:** اشاره اشتباه به «شاخه محلی origin» در `AUDIT.md` اصلاح شد (آن مورد در واقع نمایش `origin/HEAD` در خروجی شاخه‌های remote بود) و یادداشت به‌روزرسانی فاز ۱ اضافه شد.
5. **تضمین تست روی `main`:** تست‌ها پس از همگام‌سازی `main` روی همان درخت کد اجرا شدند.

## ۳. شواهد تست (روی `main`)

| بررسی | نتیجه |
|---|---|
| PHP lint روی ۵۱ فایل PHP | **PASS — ۰ خطا** |
| تست‌های واحد (۵ فایل) | **PASS — ۹۵ بررسی، ۰ شکست** (`automation: 7`, `pricing: 39`, `release: 5`, `reports: 29`, `utils: 15`) |
| تست‌های یکپارچه (۲۶ مجموعه، WordPress 7.2، WooCommerce 11.3.2، HPOS فعال) | **PASS — ۵۴۴ PASS، ۰ FAIL** |
| Browser smoke محلی | **NOT TESTED/INVALID** در این فاز؛ همان محدودیت هارنس محلی اتصال مرورگر به سرور موقت. آخرین شاهد تاریخی CI قبلی: ۵۴/۵۴ PASS. |

## ۴. وضعیت بعد از فاز

- `main` روی commit نهایی مستندات/گزارش قرار دارد و تگ `v1.11.1` روی همان commit است.
- تنها شاخه محلی باقی‌مانده `main` است.
- مراجع remote و شاخه‌های remote دست‌نخورده‌اند؛ چون طبق قوانین طلایی هیچ push انجام نشد، `origin/main` همچنان روی `3cb15b1` است و انتشار remote باید بعداً با مجوز صریح مالک انجام شود.
- بسته‌های قدیمی `dist/omniseller-hub-1.10.0.zip` و `dist/omniseller-hub-1.11.0.zip` در این فاز تغییر نکردند؛ همگام‌سازی/بازسازی بسته طبق برنامه به فاز ۱۰ موکول است.
- یافته‌های P0 و P1 کد از `AUDIT.md` (از جمله باگ حذف پیام، race صف و بارگذاری‌های بی‌سقف) همچنان باز هستند و در فازهای ۲ به بعد باید رفع شوند.

## ۵. معیارهای پذیرش فاز ۱

- [x] `main` با آخرین کد صحیح همگام شد (fast-forward بدون حذف کامیت).
- [x] شاخه‌های محلی مرده/ادغام‌شده حذف شدند.
- [x] تگ semver (`v1.11.1`) ساخته شد.
- [x] کد روی `main` همان کدی است که تست‌های lint/unit/integration روی آن PASS شدند.
- [x] هیچ push، deploy یا تغییر remote انجام نشد.
