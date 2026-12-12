# Backfilling primary responsibilities

The responsibility-history migration intentionally does not rewrite existing users' roles or authorization scopes. Existing accounts must be reviewed and backfilled separately.

## Safe procedure

1. Deploy the schema migration to a staging environment first.
2. Take a database snapshot before any write operation.
3. Run the dry-run command. It does not write data:

   php artisan farast:backfill-primary-responsibilities

4. Review the eligible and skipped counts and investigate skipped accounts before applying.
5. Run the write operation only after the dry-run has been reviewed and approved:

   php artisan farast:backfill-primary-responsibilities --apply

6. Re-run the dry-run. Newly backfilled users should no longer be eligible.
7. Verify primary uniqueness, role assignment scopes, and representative customer/staff/admin authorization flows.

## Backfill rules

- Existing active primary responsibilities are left unchanged.
- If active secondary assignments exist but no primary assignment exists, the oldest active assignment is promoted to primary. Its role and scope are not changed.
- If no active assignment exists, an account with access_control_managed = false receives a primary assignment matching its existing active legacy role. The legacy users.role value is not rewritten.
- Team supervisors receive one primary team assignment and secondary assignments for their other recognized supervisor/manager/owner teams.
- The protected master administrator is not backfilled into role_assignments; its legacy admin identity remains the source of its global authorization.
- Team supervisors without at least one organization-backed team are skipped. Resolve their team/org relationship before backfilling.
- Accounts marked access_control_managed = true with no active assignment receive a no-permission primary placeholder at own scope. Existing explicit direct grants remain intact; no legacy role permissions are inferred.
- Accounts whose legacy role is missing or inactive and which are not access-control-managed are skipped. Resolve these manually; do not guess a scope or role.

## Important

The command is deliberately conservative. A skipped account is not proof that its lifecycle is complete. Do not run the write option against production until the dry-run has been reviewed on staging, a backup is available, and the resulting authorization behavior has been verified.

## Rollback policy

This schema migration intentionally refuses automatic rollback. Dropping its tables or columns would destroy responsibility and department-membership history; leaving the schema in place while marking the migration rolled back would also desynchronize the migration ledger. Use a separately reviewed backup/restore procedure for any schema reversal.


## یکپارچه‌سازی مسئولیت‌ها و دپارتمان‌ها

- جدول مرجع مسئولیت‌های فعال و تاریخی، فقط `role_assignments` است؛ سرویس حاکمیت نیز از همین مدل استفاده می‌کند.
- جدول قدیمی `user_responsibilities` حذف نمی‌شود. migration شماره 000008 سوابق قابل‌انتقال را به `role_assignments` منتقل و با `archived_at` علامت‌گذاری می‌کند تا دادهٔ منبع برای ممیزی باقی بماند.
- نقش `responsibility` صرفاً برای ثبت عنوان مسئولیت فرعی است و هیچ مجوز مستقلی ندارد؛ از مسیر انتساب نقش اصلی یا اعطای مجوز قابل واگذاری نیست.
- جدول `departments` یک ساختار مشترک دارد: سلسله‌مراتب و تأیید حاکمیتی در کنار کلید، سازمان و وضعیت عضویت. migrationها ستون‌های موجود را حفظ و فقط ستون‌های مفقود را اضافه می‌کنند.
- عضویت یا انتساب جدید فقط به دپارتمان فعال و تأییدشده مجاز است. پیشنهاد مدیر ارشد تا تأیید مدیر اصلی قابل استفاده نیست.
