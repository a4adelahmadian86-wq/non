@extends('layouts.app')
@section('content')
@php
    $actor = auth()->user();
    $isSuperAdmin = $actor->isAdmin();
    $roleLabels = [
        \App\Models\User::ROLE_ADMIN => 'مدیر اصلی',
        \App\Models\User::ROLE_ORGANIZATION_MANAGER => 'مدیر سازمان',
        \App\Models\User::ROLE_TEAM_SUPERVISOR => 'سرپرست تیم',
        \App\Models\User::ROLE_EMPLOYEE => 'کارمند',
        \App\Models\User::ROLE_OBSERVER => 'ناظر',
        \App\Models\User::ROLE_GUEST => 'مهمان',
    ];
@endphp
<div class="farast-admin" dir="rtl">
    @include('admin.partials.sidebar')

    <main class="farast-admin-main">
        <header class="farast-admin-topbar">
            <div class="farast-admin-heading">
                <div class="farast-admin-kicker"><span></span> USER MANAGEMENT</div>
                <h1>مدیریت کاربران</h1>
                <p>فهرست کامل با جستجو، فیلتر نقش/وضعیت، تغییر نقش و کنترل دسترسی — فقط درون دامنهٔ مجاز شما.</p>
            </div>
            <div class="farast-admin-top-actions">
                <a href="{{ route('admin.index') }}" class="admin-ghost"><i class="fa-solid fa-gauge-high"></i> بازگشت به داشبورد</a>
                <div class="farast-admin-user"><span>{{ mb_substr($actor->name ?: 'م', 0, 1) }}</span><div><b>{{ $actor->name }}</b><small>{{ $roleLabels[$actor->role] ?? $actor->role }}</small></div></div>
            </div>
        </header>

        @if(session('status'))
            <div class="farast-admin-toast"><i class="fa-solid fa-circle-check"></i><span>{{ session('status') }}</span></div>
        @endif

        <section id="users-directory" class="admin-section admin-panel-wide">
            <div class="admin-panel-head">
                <div><span class="panel-eyebrow">DIRECTORY</span><h2>فهرست کاربران</h2><p>عملیات نوشتاری (مسدودی، نقش، capabilities) تابع RBAC+Scope است و خارج از دامنهٔ شما مسدود می‌شود.</p></div>
                <span class="count-chip">{{ number_format($users->total()) }} نتیجه</span>
            </div>

            <form method="get" action="{{ route('admin.users') }}" class="settings-modern" style="margin-bottom:18px">
                <label class="modern-field"><span><i class="fa-solid fa-magnifying-glass"></i> جستجو</span><input name="q" value="{{ $filters['q'] }}" placeholder="نام، موبایل یا ایمیل"></label>
                <label class="modern-field"><span><i class="fa-solid fa-user-tag"></i> نقش</span>
                    <select name="role">
                        <option value="">همه نقش‌ها</option>
                        @foreach(\App\Models\User::DASHBOARD_ROLES as $r)<option value="{{ $r }}" @selected($filters['role']===$r)>{{ $roleLabels[$r] ?? $r }}</option>@endforeach
                    </select>
                </label>
                <label class="modern-field"><span><i class="fa-solid fa-toggle-half"></i> وضعیت</span>
                    <select name="status">
                        <option value="">همه</option>
                        <option value="active" @selected($filters['status']==='active')>فعال</option>
                        <option value="blocked" @selected($filters['status']==='blocked')>مسدود</option>
                    </select>
                </label>
                <div class="settings-submit" style="grid-column:1/-1"><button class="admin-primary"><i class="fa-solid fa-filter"></i> اعمال فیلتر</button></div>
            </form>

            @if(($canManageStaffLifecycle ?? false))
                <details style="margin:0 0 16px;padding:14px;border:1px solid #e1e7f0;border-radius:12px;background:#fbfcff">
                    <summary style="cursor:pointer;font-weight:700;color:#263b5c">ایجاد حساب نیروی جدید</summary>
                    <form method="post" action="{{ route('admin.access-control.users.store') }}" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-top:12px">
                        @csrf
                        <input name="name" required minlength="2" maxlength="120" placeholder="نام و نام خانوادگی">
                        <input name="mobile" required inputmode="numeric" maxlength="32" placeholder="شماره موبایل ۰۹۱۲...">
                        <select name="role_key" required>
                            <option value="">مسئولیت اصلی</option>
                            @foreach($responsibilityRoles->whereNotIn('key', ['user']) as $staffRole)
                                <option value="{{ $staffRole->key }}">{{ $staffRole->name }}</option>
                            @endforeach
                        </select>
                        <input name="title" required maxlength="160" placeholder="عنوان مسئولیت">
                        <select name="scope" required>
                            <option value="own">محدوده شخصی</option>
                            <option value="organization">سازمانی</option>
                            <option value="team">تیمی</option>
                            <option value="global">سراسری</option>
                        </select>
                        <select name="organization_id"><option value="">سازمان</option>@foreach($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach</select>
                        <select name="team_id"><option value="">تیم</option>@foreach($teams as $team)<option value="{{ $team->id }}">{{ $team->name }}</option>@endforeach</select>
                        <select name="department_id"><option value="">بدون دپارتمان</option>@foreach($departments as $department)<option value="{{ $department->id }}">{{ $department->name }}</option>@endforeach</select>
                        <button class="save-mini" type="submit">ایجاد حساب و مسئولیت اصلی</button>
                    </form>
                </details>
                <details style="margin:0 0 16px;padding:14px;border:1px solid #e1e7f0;border-radius:12px;background:#fbfcff">
                    <summary style="cursor:pointer;font-weight:700;color:#263b5c">ایجاد دپارتمان</summary>
                    <form method="post" action="{{ route('admin.access-control.departments.store') }}" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-top:12px">
                        @csrf
                        <input name="name" required maxlength="160" placeholder="نام دپارتمان">
                        <input name="key" required maxlength="100" pattern="[a-z][a-z0-9_-]{1,99}" placeholder="کلید لاتین مانند sales">
                        <select name="organization_id"><option value="">دپارتمان سراسری</option>@foreach($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach</select>
                        <button class="save-mini" type="submit">ایجاد دپارتمان</button>
                    </form>
                </details>
            @endif

            <div class="user-modern-list">
                @forelse($users as $u)
                    @php $cap = app(\App\Services\CapabilityService::class)->forUser($u); @endphp
                    <article class="user-modern-row">
                        <div class="user-identity">
                            <span class="user-modern-avatar">{{ mb_substr($u->name ?: 'ک', 0, 1) }}</span>
                            <div>
                                <b>{{ $u->name ?: 'کاربر بدون نام' }}</b>
                                <small>{{ $u->mobile }} @if($u->email) · {{ $u->email }} @endif @if($u->organization) · {{ $u->organization->name }} @endif</small>
                            </div>
                        </div>
                        <div class="user-state">
                            <span class="state-badge {{ $u->is_blocked ? 'blocked' : 'active' }}">{{ $u->is_blocked ? 'مسدود' : 'فعال' }}</span>
                            <span class="role-badge">{{ $roleLabels[$u->role] ?? $u->role }}</span>
                        </div>
                        @if(($canManageStaffLifecycle ?? false) && !$u->isAdmin())
                            <div style="flex:1 1 100%;display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:11px">
                                <b>سوابق مسئولیت:</b>
                                @forelse(($responsibilityAssignments->get($u->id) ?? collect()) as $assignment)
                                    <span class="role-badge">{{ $assignment->title ?: $assignment->role_key }} · {{ $assignment->is_primary ? 'اصلی' : 'فرعی' }} · {{ $assignment->scope }} · {{ $assignment->is_future ? 'زمان‌بندی‌شده' : ($assignment->is_active ? 'فعال' : 'پایان‌یافته/منقضی') }}@if($assignment->department_name) · {{ $assignment->department_name }} @endif</span>
                                    @if(!$assignment->is_primary && ($assignment->is_active || $assignment->is_future))
                                        <form method="post" action="{{ route('admin.access-control.responsibility.end', $assignment->id) }}" style="display:inline">
                                            @csrf @method('DELETE')
                                            <button class="block-mini" type="submit" title="پایان مسئولیت فرعی">پایان</button>
                                        </form>
                                    @endif
                                @empty
                                    <span style="color:#9aa5b5">سابقه مسئولیتی ثبت نشده است</span>
                                @endforelse
                                @if(($departmentMembershipHistory->get($u->id) ?? collect())->isNotEmpty())
                                    <b style="margin-right:8px">تاریخچه عضویت دپارتمان:</b>
                                    @foreach($departmentMembershipHistory->get($u->id) as $membership)
                                        <span class="role-badge">{{ $membership->department_name }} · {{ \Illuminate\Support\Carbon::parse($membership->joined_at)->format('Y-m-d') }} تا {{ $membership->left_at ? \Illuminate\Support\Carbon::parse($membership->left_at)->format('Y-m-d') : 'اکنون' }}</span>
                                    @endforeach
                                @endif
                            </div>
                            <details style="flex:1 1 100%;margin-top:8px;padding:14px;border:1px solid #e1e7f0;border-radius:12px;background:#fbfcff">
                                <summary style="cursor:pointer;font-weight:700;color:#263b5c">مدیریت مسئولیت و عضویت دپارتمان</summary>
                                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;margin-top:14px">
                                    <form method="post" action="{{ route('admin.access-control.users.responsibility.primary', $u) }}" style="display:grid;gap:7px;padding:12px;background:#fff;border:1px solid #e7ebf2;border-radius:10px">
                                        @csrf
                                        <b>تعیین مسئولیت اصلی</b>
                                        <select name="role_key" required>@foreach($responsibilityRoles as $r)<option value="{{ $r->key }}">{{ $r->name }}</option>@endforeach</select>
                                        <input name="title" required maxlength="160" placeholder="عنوان مسئولیت">
                                        <select name="scope" required><option value="own">شخصی</option><option value="team">تیمی</option><option value="organization">سازمانی</option><option value="global">سراسری</option></select>
                                        <select name="organization_id"><option value="">بدون سازمان</option>@foreach($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach</select>
                                        <select name="team_id"><option value="">بدون تیم</option>@foreach($teams as $team)<option value="{{ $team->id }}">{{ $team->name }} ({{ $team->organization_id }})</option>@endforeach</select>
                                        <select name="department_id"><option value="">بدون دپارتمان</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }} ({{ $d->organization_id ? 'سازمان #'.$d->organization_id : 'سراسری' }})</option>@endforeach</select>
                                        <button class="save-mini" type="submit">ثبت مسئولیت اصلی</button>
                                    </form>
                                    <form method="post" action="{{ route('admin.access-control.users.responsibility.secondary', $u) }}" style="display:grid;gap:7px;padding:12px;background:#fff;border:1px solid #e7ebf2;border-radius:10px">
                                        @csrf
                                        <b>افزودن مسئولیت فرعی</b>
                                        <select name="role_key" required>@foreach($responsibilityRoles as $r)<option value="{{ $r->key }}">{{ $r->name }}</option>@endforeach</select>
                                        <input name="title" required maxlength="160" placeholder="عنوان مسئولیت">
                                        <select name="scope" required><option value="own">شخصی</option><option value="team">تیمی</option><option value="organization">سازمانی</option><option value="global">سراسری</option></select>
                                        <select name="organization_id"><option value="">بدون سازمان</option>@foreach($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach</select>
                                        <select name="team_id"><option value="">بدون تیم</option>@foreach($teams as $team)<option value="{{ $team->id }}">{{ $team->name }} ({{ $team->organization_id }})</option>@endforeach</select>
                                        <select name="department_id"><option value="">بدون دپارتمان</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }} ({{ $d->organization_id ? 'سازمان #'.$d->organization_id : 'سراسری' }})</option>@endforeach</select>
                                        <button class="save-mini" type="submit">افزودن مسئولیت فرعی</button>
                                    </form>
                                    <form method="post" action="{{ route('admin.access-control.users.departments.update', $u) }}" style="display:grid;gap:7px;padding:12px;background:#fff;border:1px solid #e7ebf2;border-radius:10px">
                                        @csrf @method('PUT')
                                        <b>عضویت دپارتمان</b>
                                        <select name="department_id" required>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }} ({{ $d->organization_id ? 'سازمان #'.$d->organization_id : 'سراسری' }})</option>@endforeach</select>
                                        <input type="hidden" name="member" value="1">
                                        <button class="save-mini" type="submit">افزودن به دپارتمان</button>
                                        <button class="block-mini" type="submit" onclick="this.form.elements.member.value='0'">خروج از دپارتمان انتخاب‌شده</button>
                                    </form>
                                    <form method="post" action="{{ route('admin.access-control.users.dismiss', $u) }}" style="display:grid;gap:7px;padding:12px;background:#fff8f4;border:1px solid #f0ded3;border-radius:10px">
                                        @csrf
                                        <b>برکناری و بازگردانی به مشتری عادی</b>
                                        <p style="font-size:11px;color:#7b6a60;margin:0">دسترسی‌های پرسنلی پایان می‌یابد؛ سوابق خرید، فایل‌ها و داده‌های مالکیتی حذف نمی‌شوند.</p>
                                        <button class="block-mini" type="submit" onclick="return confirm('همکاری این فرد پایان یابد و دسترسی مشتری عادی حفظ شود؟')">برکناری</button>
                                    </form>
                                </div>
                            </details>
                        @endif
                        @if($isSuperAdmin && !$u->isAdmin())
                            <form method="post" action="{{ route('admin.users.role', $u) }}" style="display:inline">@csrf
                                <label style="display:flex;gap:6px;align-items:center">
                                    <select name="role" style="padding:6px 8px;border-radius:8px;border:1px solid #d7dbe7">
                                        @foreach(array_filter(\App\Models\User::DASHBOARD_ROLES, fn ($r) => $r !== \App\Models\User::ROLE_ADMIN) as $r)<option value="{{ $r }}" @selected($u->role===$r)>{{ $roleLabels[$r] ?? $r }}</option>@endforeach
                                    </select>
                                    <button class="save-mini" title="ذخیره نقش"><i class="fa-solid fa-user-tag"></i></button>
                                </label>
                            </form>
                        @endif
                        @if(!$u->isAdmin())
                            <form method="post" action="{{ route('admin.user.capabilities', $u) }}" class="user-modern-controls">
                                @csrf
                                <div class="user-toggles">@foreach(['can_type'=>'تایپ','can_ai'=>'AI','can_voice'=>'صوت','can_export_docx'=>'Word','can_export_pdf'=>'PDF','can_support'=>'پشتیبانی'] as $key=>$label)<label title="{{ $label }}"><input type="hidden" name="{{ $key }}" value="0"><input type="checkbox" name="{{ $key }}" value="1" {{ $cap[$key] ? 'checked' : '' }}><span>{{ $label }}</span></label>@endforeach</div>
                                <div class="user-limits"><label>رایگان/هفته<input type="number" name="weekly_free_pages" value="{{ $cap['weekly_free_pages'] }}" min="0"></label><label>MB<input type="number" name="max_file_mb" value="{{ $cap['max_file_mb'] }}" min="1"></label><label>AI/روز<input type="number" name="daily_ai_requests" value="{{ $cap['daily_ai_requests'] }}" min="0"></label></div>
                                <div class="user-actions"><button class="save-mini"><i class="fa-solid fa-floppy-disk"></i> ذخیره</button><button type="submit" formaction="{{ route('admin.user.toggle', $u) }}" formmethod="post" class="block-mini">{{ $u->is_blocked ? 'رفع مسدودی' : 'مسدود کردن' }}</button></div>
                            </form>
                        @else
                            <div class="master-unlimited"><i class="fa-solid fa-infinity"></i> مدیر اصلی · نامحدود</div>
                        @endif
                    </article>
                @empty
                    <div class="admin-empty">کاربری با این فیلترها در دامنهٔ دسترسی شما یافت نشد.</div>
                @endforelse
            </div>

            {{ $users->links() }}
        </section>
    </main>
</div>
@endsection
