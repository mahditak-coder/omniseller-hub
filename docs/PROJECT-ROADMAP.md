# نقشه راه پروژه OmniSeller Hub

مرجع: `docs/MASTER-ARCHITECTURE-IMPLEMENTATION-PLAN.md` (بخش ۱۰)

| فاز | هدف | وابستگی | معیار پذیرش | وضعیت |
|---|---|---|---|---|
| 0 | Baseline و تأیید نقص‌ها (فقط ممیزی) | — | Defect Register مستند؛ بدون تغییر رفتار | **COMPLETE** |
| 1 | ایمنی مالی و زمان‌بندی | Phase 0 تأییدشده | اقدام تکراری امن؛ کمپین در ویرایش/لغو/Cron ازدست‌رفته/خطای جزئی تست‌شده | **IN_PROGRESS (PARTIAL)** |
| 2 | موجودی مرکزی و سفارش Canonical | Phase 1 | یک منبع موجودی؛ بدون کاهش دوباره؛ سفارش دستی Canonical | **IN_PROGRESS (Scope درخواستی COMPLETE)** |
| 3 | Operation Center | Phase 2 | نتیجه هر آیتم، Retry امن، وضعیت Unknown، کارگر متوقف | **IN_PROGRESS (Scope درخواستی COMPLETE)** |
| 4 | همگام‌سازی کانال و امکان‌سنجی تلگرام | Phase 3 | تغییر تستی نتیجه تأییدشده یا خطای صریح؛ بدون ادعای جعلی | **IN_PROGRESS (Scope درخواستی COMPLETE؛ LIVE BLOCKED)** |
| 5 | عملیات محصول و قیمت کانال | Phase 4 | Preview/Apply/Audit/Retry امن؛ فرمول تست‌شده | **IN_PROGRESS (Scope درخواستی COMPLETE)** |
| 6 | Workspace محصول و داشبورد | Phase 5 | وضعیت محصول/کانال در یک نما؛ متریک با منبع و تازگی | **IN_PROGRESS (Scope درخواستی COMPLETE)** |
| 7 | کمپین، گزارش، اعلان | Phase 6 | گزارش تطبیق‌پذیر؛ Queued/Logged/Delivered جدا | NOT_STARTED |
| 8 | آینده | تأیید جداگانه | بدون تصمیم محصول شروع نمی‌شود | NOT_STARTED |

## قواعد اجرا

- هر فاز فقط پس از پذیرش فاز قبلی.
- هر تغییر High باید تست Regression داشته باشد.
- هیچ فاز بدون داده و شاهد واقعی COMPLETE نمی‌شود.
- تغییر Scope یا معماری به ADR و تأیید انسانی نیاز دارد.
