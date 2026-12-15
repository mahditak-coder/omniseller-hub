# وضعیت پروژه OmniSeller Hub

آخرین به‌روزرسانی: ۱۵ دسامبر ۲۰۲۶

| مورد | مقدار |
|---|---|
| فاز جاری | **Phase 3 — Operation Center** |
| وضعیت | **PARTIAL — Operation Center کامل؛ ادغام فیزیکی صف و پردازش موازی Batch واگذار شد — منتظر تأیید Phase 4** |
| نسخه | 1.5.0 |
| شاخه | `phase-3-operation-center` (مبنا: `phase-2-inventory-orders`) |
| آخرین نسخه ثبت‌شده | Commit مستندات Phase 0 روی همین شاخه |
| آخرین تست موفق | واحد ۷۰/۷۰ · یکپارچه ۱۵۳/۱۵۳ · مرورگر ۲۴/۲۴ |
| سند مرجع | `docs/MASTER-ARCHITECTURE-IMPLEMENTATION-PLAN.md` |

## وضعیت فازها

| فاز | وضعیت | توضیح |
|---|---|---|
| Phase 0 | COMPLETE | ممیزی انجام شد؛ بدون تغییر Production |
| Phase 1 | PARTIALLY COMPLETE (تأییدشده) | قفل موازی Batch به Phase 3 منتقل شد |
| Phase 2 | COMPLETE (Scope درخواستی) | حذف تخصیص/چند انبار باز است |
| Phase 3 | IN_PROGRESS | Operation Center کامل؛ ادغام فیزیکی صف و Batch موازی واگذار شد |
| Phase 4–7 | NOT_STARTED | پس از پذیرش Phase 3 |
| Phase 8 | NOT_STARTED | نیازمند تصمیم محصول جداگانه |

## موانع (Blockers)

1. تأیید کاربر برای شروع Phase 1.
2. تصمیم درباره حذف ترب، چند انبار/تخصیص، و سطح اتصال بله (بخش ۲۰ گزارش Phase 0).
3. دسترسی به توکن/کانال معتبر برای ارسال زنده تلگرام و بله → **BLOCKED**.

## ریسک‌های اصلی

- هم‌پوشانی قیمت کمپین و قانون کانال (F-03)
- منطقه زمانی کمپین (F-05)
- زمان‌بندی‌نشدن پایان کمپین (F-04)
- انباشت قیمت بازار (F-02)
- ادعای رزرو/چند انبار بدون اتصال به سفارش (F-06, F-19)
- Torob در Scope فعلی (F-18)

جزئیات در `docs/PHASE-0-AUDIT-REPORT.md`.
