# تصمیمات معماری (ADR Index)

هر تغییر در تصمیم تأییدشده Master Architecture نیازمند یک ADR جدید در همین پوشه و تأیید انسانی است.

قالب نام‌گذاری: `ADR-XXX-short-title.md`

## تصمیمات تأییدشده مرجع

- ADR-001 تا ADR-008 در `docs/MASTER-ARCHITECTURE-IMPLEMENTATION-PLAN.md` بخش ۳ ثبت شده‌اند.

## ADRهای ثبت‌شده

| شناسه | موضوع | وضعیت |
|---|---|---|
| [ADR-009](ADR-009-channel-price-operations.md) | انتقال اعمال قوانین کانال به Operation Center | **Accepted as future direction — implementation NOT authorized** |
| [ADR-010](ADR-010-v1-scope-exclusions.md) | محدوده v1 و استثناهای تأییدشده (Torob، چند انبار/تخصیص، بله، سود، دریافت سفارش کانال) | **Accepted** |
| [ADR-011](ADR-011-hpos-disabled-release-gate.md) | سازگاری HPOS غیرفعال به‌عنوان Release Gate | **Accepted** |
| [ADR-012](ADR-012-connector-capability-truthfulness.md) | تطابق قابلیت‌های اعلام‌شده Connector با رفتار پیاده‌سازی‌شده | **Accepted** |

## تصمیمات باز (نیازمند تصمیم انسانی)

| شناسه | موضوع | گزینه‌ها | وضعیت |
|---|---|---|---|
| OPEN-01 | حذف ترب | حذف اکنون / تعویق / حفظ | **حل‌شده توسط ADR-010**: خارج از v1؛ بدون حذف داده؛ برنامه Deprecation جداگانه |
| OPEN-02 | چند انبار و تخصیص کانال | حذف از UX / حفظ اختیاری / اتصال واقعی | **حل‌شده توسط ADR-010**: خارج از v1؛ ممیزی پیش از پیشنهاد حذف/Deprecation |
| OPEN-03 | سطح اتصال بله | Feasibility Spike / انتشار سطح ۱ / تعویق | **حل‌شده توسط ADR-010**: فقط Feasibility/Spike؛ Connector تولیدی بدون تأیید جداگانه ممنوع |
| OPEN-04 | رزرو موجودی | حذف از v1 / اتصال به سفارش کانال | OPEN |
| OPEN-05 | مدل Capability | Capabilityهای جدید / ادامه manage_woocommerce | OPEN — اصل صداقت قابلیت با ADR-012 پذیرفته شد؛ تفکیک Capability باز است |
| OPEN-06 | گزارش سود | فقط درآمد / سود با مدل هزینه کامل | **حل‌شده توسط ADR-010**: گزارش سود و ارزش انبار تا طراحی/تأیید مدل هزینه ممنوع؛ گزارش فروش WooCommerce مجاز است |
| OPEN-07 | اولویت Phase 1 | ترتیب پیشنهادی گزارش Phase 0 | **تاریخی**: فازهای ۱ تا ۶ اجرا/تحویل شدند |
| OPEN-08 | ادغام PR #1 | ادغام پیش از Phase 1 / ادامه روی شاخه | OPEN |

ADR-009 به‌عنوان جهت آینده پذیرفته شده است، اما اجرای آن در Phase 7A مجاز نیست و هیچ Schema یا مسیر Batch جدیدی برای آن ساخته نشد.
