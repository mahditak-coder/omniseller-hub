# وضعیت پروژه OmniSeller Hub

آخرین به‌روزرسانی: ۱۵ دسامبر ۲۰۲۶

| مورد | مقدار |
|---|---|
| فاز جاری | **Phase 4 — Channel Synchronization** |
| وضعیت | **COMPLETE برای Scope درخواستی؛ کانال‌های زنده BLOCKED — منتظر تأیید Phase 5** |
| نسخه | 1.6.0 |
| شاخه | `phase-4-channel-sync` (مبنا: `phase-3-operation-center`) |
| آخرین نسخه ثبت‌شده | Commit مستندات Phase 0 روی همین شاخه |
| آخرین تست موفق | واحد ۷۰/۷۰ · یکپارچه ۱۷۱/۱۷۱ · مرورگر ۲۴/۲۴ |
| سند مرجع | `docs/MASTER-ARCHITECTURE-IMPLEMENTATION-PLAN.md` |

## وضعیت فازها

| فاز | وضعیت | توضیح |
|---|---|---|
| Phase 0 | COMPLETE | ممیزی انجام شد؛ بدون تغییر Production |
| Phase 1 | PARTIALLY COMPLETE (تأییدشده) | قفل موازی Batch به Phase 3 منتقل شد |
| Phase 2 | COMPLETE (Scope درخواستی) | حذف تخصیص/چند انبار باز است |
| Phase 3 | COMPLETE (Scope درخواستی) | ادغام فیزیکی صف و Batch موازی واگذار شد |
| Phase 4 | IN_PROGRESS | Telegram sync کامل با HTTP جعلی؛ Bale فقط امکان‌سنجی؛ LIVE BLOCKED |
| Phase 5–7 | NOT_STARTED | پس از پذیرش Phase 4 |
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
