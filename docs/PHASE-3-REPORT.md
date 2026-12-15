# Phase 3 Report — Operation Center

- تاریخ: ۱۵ دسامبر ۲۰۲۶
- شاخه: `phase-3-operation-center`
- نسخه: `1.5.0`
- وضعیت: **COMPLETE برای Scope درخواستی** · **PARTIAL برای پردازش موازی Batch** (طراحی بررسی شد؛ پیاده‌سازی به تصمیم معماری جداگانه واگذار شد)
- هیچ عملیات واقعی روی فروشگاه یا کانال‌ها اجرا نشد؛ تست‌ها فقط روی نصب دورانداختنی `runtime/ci-repro`.

## معماری قبل

```
Action Scheduler
├─ osh_process_batch → OSH_Batches (batches + batch_items)
│   ├─ قفل کل Batch، پردازش سریالی آیتم‌ها
│   ├─ Retry/Backoff/Dead Letter برای آیتم‌ها
│   └─ UI در صفحه قیمت‌گذاری
└─ osh_process_job → jobs (یک ردیف برای هر ارسال)
    ├─ Claim اتمی، Retry/Backoff برای خطاهای گذرا
    ├─ Timeout مبهم → failed (نه unknown)
    └─ UI در مرکز همگام‌سازی/گزارش‌ها
```

مشکلات: دو مدل وضعیت، دو UI، نبود Actor/Correlation، یکسان‌شدن Unknown با Failed، و بدون امکان تطبیق دستی.

## معماری بعد (مرحله‌ای و سازگار)

```
Action Scheduler
├─ osh_process_batch → OSH_Batches  ─┐
└─ osh_process_job   → jobs          ─┴─ OSH_Operations (read-only UNION)
                                         ├─ وضعیت نرمال‌شده
                                         ├─ Actor + Correlation
                                         ├─ Progress و نتیجه هر آیتم
                                         ├─ Unknown جدا + Reconcile دستی
                                         └─ یک UI در مرکز عملیات (osh-sync)
```

**ادغام ذخیره‌سازی انجام نشد.** دو صف همچنان مستقل ذخیره می‌شوند، اما یک مدل خواندن و یک UI دارند. دلیل: ادغام فیزیکی جدول‌ها نیازمند Migration پرریسک، بازنویسی Batch/Job و آزمون هم‌زمانی گسترده است و ارزش فوری آن کمتر از ریسکش است. این تصمیم در ADR آینده قابل ثبت است.

## تغییرات

| فایل | تغییر |
|---|---|
| `includes/class-osh-operations.php` | جدید — UNION خواندنی Batch/Job، نرمال‌سازی وضعیت، فیلتر نوع/وضعیت/بازیگر/Correlation، صفحه‌بندی، فهرست بازیگران |
| `omniseller-hub.php` | `correlation_id` و `actor_id` هنگام enqueue/create؛ وضعیت `unknown` برای Timeout و 5xx نهایی؛ `recoverJobs` → unknown؛ `reconcileJob` و هندلر؛ UI عملیات یکپارچه؛ ستون Unknown در سلامت کانال؛ شمارش «نیازمند بررسی» در داشبورد |
| `includes/class-osh-batches.php` | ثبت Correlation/Actor در `create()` |
| `includes/class-osh-connectors.php` | افزودن `http_status` به نتیجه خطای HTTP برای تفکیک 5xx |
| `includes/class-osh-upgrades.php` | Migration `1.5.0` — افزودن ستون‌های عملیات |
| `readme.txt` | نسخه و changelog 1.5.0 |
| `tests/integration/test-phase3.php` | جدید — ۲۰ بررسی |
| `tests/run-integration.sh` | افزودن مجموعه phase3 |

## Migration

- `jobs` و `batches`: ستون‌های `correlation_id varchar(64) NOT NULL DEFAULT ''`، `actor_id bigint unsigned NOT NULL DEFAULT 0` و ایندکس `correlation_id`.
- داده قدیمی backfill نمی‌شود؛ ردیف‌های قدیمی در UI با `—` نمایش داده می‌شوند.
- وضعیت‌های قبلی حفظ می‌شوند. `unknown` فقط برای ردیف‌های جدید/به‌روزشده استفاده می‌شود.
- Jobهای pending قدیمی بدون Correlation همچنان پردازش می‌شوند.
- هیچ جدولی DROP یا تغییر نام داده نشد.
- نسخه‌بندی با `OSH_Upgrades` و checkpoint انجام می‌شود.

## تست‌ها

| لایه | تعداد | نتیجه |
|---|---|---|
| PHP lint | همه فایل‌ها | **PASS** |
| تست واحد | ۷۰ بررسی | **PASS** |
| تست یکپارچه | ۱۵۳ بررسی در ۱۱ مجموعه | **PASS** روی `osh_ci_repro` |
| مرورگر Chromium/CDP | ۲۴ بررسی | **PASS** |
| Phase 3 مستقل | ۲۰ بررسی | **PASS** |

پوشش Phase 3: Correlation/Actor هر دو صف، Timeout → Unknown، ممنوعیت Retry کورکورانه، تطبیق دستی sent/not_sent، شناسه پیام، عدم تطبیق دوباره، کارگر متوقف → Unknown، نرمال‌سازی وضعیت، فیلتر Correlation/نوع/وضعیت/بازیگر، صفحه‌بندی و رندر UI.

## HPOS و سازگاری

- HPOS فعال: تست سفارش‌ها PASS.
- **HPOS غیرفعال: NOT TESTED** و در برنامه آزمون سازگاری ثبت شده است.
- هیچ کاهش موجودی موازی اضافه نشد؛ سفارش‌ها همچنان Canonical ووکامرس‌اند.
- پردازش موازی Batch پیاده نشد. بررسی نشان داد برای آن به claim هر آیتم، قفل مشورتی، بازسازی شمارنده‌ها و Migration آیتم‌های در جریان نیاز است؛ این تغییر در این فاز امن تلقی نشد و به تصمیم معماری بعدی واگذار شد.

## معیارهای پذیرش

- [x] بررسی دو صف و وابستگی‌ها
- [x] ثبت نتیجه مستقل هر عملیات و آیتم
- [x] Correlation ID و Actor
- [x] Retry طبقه‌بندی‌شده با Backoff و محدودیت
- [x] Unknown جدا و امکان Reconciliation
- [x] تشخیص Worker متوقف و عملیات معطل
- [x] مشاهده‌پذیری UI
- [x] جلوگیری از ارسال/تغییر تکراری
- [x] بررسی Migration و سازگاری Jobهای موجود
- [x] تست Regression/Integration/Failure/Idempotency
- [x] ثبت HPOS غیرفعال در برنامه آزمون
- [x] بدون عملیات واقعی روی فروشگاه
- [ ] ادغام فیزیکی صف‌ها (عمداً به ADR بعدی واگذار شد)
- [ ] پردازش موازی Batch (عمداً واگذار شد)

## ریسک‌های باقی‌مانده

- وضعیت `unknown` در گزارش‌های قدیمی که فقط `failed` را فیلتر می‌کنند دیده نمی‌شود؛ مرکز عملیات آن را پوشش می‌دهد.
- تطبیق دستی به قضاوت اپراتور وابسته است؛`remote_id` اختیاری است.
- ادغام فیزیکی صف‌ها و پردازش موازی Batch همچنان باز است.
- HPOS غیرفعال و بازبینی امنیتی مستقل تست نشده‌اند.

## Commit

- این فاز روی شاخه `phase-3-operation-center` ثبت می‌شود؛ برای SHA دقیق: `git log --oneline -1` در `export-plugin`.
- وضعیت GitHub Actions پس از Push در گزارش Milestone ثبت می‌شود.
