@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/user-dashboard.css') }}?v=20261107a">
<link rel="stylesheet" href="{{ asset('css/dashboard-workbench.css') }}?v=20261209a">
@endpush

@section('content')
<div class="container user-dashboard workbench" dir="rtl">
    <header class="user-dashboard__hero">
        <div>
            <span class="user-dashboard__eyebrow"><i class="fa-solid fa-sitemap"></i> حاکمیت</span>
            <h1>حاکمیت و دسترسی</h1>
            <p>{{ $isAdmin ? 'تأیید پیشنهادها، دپارتمان‌ها، مسئولیت‌ها و چرخه حساب کاربران.' : 'پیشنهادهای شما برای تأیید مدیر اصلی. خارج از محدوده اختیار، فقط پیشنهاد ثبت می‌شود.' }}</p>
        </div>
        <div class="user-dashboard__hero-actions">
            <a class="user-dashboard__button user-dashboard__button--quiet" href="{{ route('dashboard') }}"><i class="fa-solid fa-arrow-right"></i> بازگشت به داشبورد</a>
        </div>
    </header>

    @if(session('status'))<div class="workbench__flash" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="workbench__flash workbench__flash--error" role="alert">{{ $errors->first() }}</div>@endif

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">پیشنهادها</span><h2>تغییر دسترسی در انتظار تأیید</h2></div></div>
        @forelse($proposals as $p)
            <div class="workbench__item workbench__item--role">
                <span><strong>{{ $actionLabels[$p->action] ?? $p->action }}</strong>
                    — پیشنهاددهنده: {{ $p->proposer_name }} ({{ $p->proposer_mobile }})
                    @if($p->subject_name) — برای: {{ $p->subject_name }} ({{ $p->subject_mobile }}) @endif
                    <br><code dir="ltr">{{ $p->payload }}</code></span>
                @if($isAdmin)
                <form method="post" action="{{ route('governance.proposals.decide', ['id' => $p->id]) }}">
                    @csrf
                    <input type="text" name="note" maxlength="500" placeholder="یادداشت (اختیاری)">
                    <button name="decision" value="approve" class="user-dashboard__button user-dashboard__button--primary">تأیید و اجرا</button>
                    <button name="decision" value="reject" class="user-dashboard__button user-dashboard__button--quiet">رد</button>
                </form>
                @endif
            </div>
        @empty
            <div class="user-dashboard__empty user-dashboard__empty--small"><span>پیشنهادی در انتظار نیست.</span></div>
        @endforelse
    </section>


    @if(!$isAdmin && $isSenior)
    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">درخواست اختیار</span><h2>پیشنهاد تغییر نقش یا مجوز</h2>
            <p>این درخواست هیچ دسترسی‌ای را فوراً تغییر نمی‌دهد؛ فقط پس از بررسی و تأیید مدیر اصلی اجرا خواهد شد.</p></div></div>
        <form method="post" action="{{ route('governance.access.propose') }}" class="workbench__item workbench__item--role">
            @csrf
            <input type="hidden" name="action" value="assign_role">
            <input type="text" name="mobile" placeholder="موبایل کاربر هدف" required>
            <select name="role_key" required><option value="">نقش پیشنهادی</option>@foreach($proposalRoles as $role)<option value="{{ $role->key }}">{{ $role->name }}</option>@endforeach</select>
            <select name="scope" required><option value="own">شخصی</option><option value="team">تیم</option><option value="organization">سازمان</option><option value="global">سراسری</option></select>
            <input type="number" name="organization_id" min="1" placeholder="شناسه سازمان (در صورت نیاز)">
            <input type="number" name="team_id" min="1" placeholder="شناسه تیم (در صورت نیاز)">
            <input type="datetime-local" name="starts_at" aria-label="زمان شروع (اختیاری)">
            <input type="datetime-local" name="expires_at" aria-label="زمان پایان (اختیاری)">
            <input type="text" name="note" maxlength="500" placeholder="دلیل/توضیح برای مدیر اصلی">
            <button type="submit" class="user-dashboard__button user-dashboard__button--primary">ثبت پیشنهاد نقش</button>
        </form>
        <form method="post" action="{{ route('governance.access.propose') }}" class="workbench__item workbench__item--role">
            @csrf
            <input type="hidden" name="action" value="grant_permission">
            <input type="text" name="mobile" placeholder="موبایل کاربر هدف" required>
            <select name="permission" required><option value="">مجوز پیشنهادی</option>@foreach($proposalPermissions as $permission)<option value="{{ $permission->key }}">{{ $permission->label }} ({{ $permission->key }})</option>@endforeach</select>
            <select name="effect" required><option value="allow">اعطا</option><option value="deny">محدودسازی</option></select>
            <select name="scope" required><option value="own">شخصی</option><option value="team">تیم</option><option value="organization">سازمان</option><option value="global">سراسری</option></select>
            <input type="number" name="organization_id" min="1" placeholder="شناسه سازمان (در صورت نیاز)">
            <input type="number" name="team_id" min="1" placeholder="شناسه تیم (در صورت نیاز)">
            <input type="datetime-local" name="starts_at" aria-label="زمان شروع (اختیاری)">
            <input type="datetime-local" name="expires_at" aria-label="زمان پایان (اختیاری)">
            <input type="text" name="note" maxlength="500" placeholder="دلیل/توضیح برای مدیر اصلی">
            <button type="submit" class="user-dashboard__button user-dashboard__button--primary">ثبت پیشنهاد مجوز</button>
        </form>
    </section>
    @endif

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">ساختار سازمانی</span><h2>دپارتمان‌ها</h2></div></div>
        @foreach($pendingDepartments as $d)
            <div class="workbench__item workbench__item--role"><span>در انتظار تأیید: <strong>{{ $d->name }}</strong></span>
                @if($isAdmin)
                <form method="post" action="{{ route('governance.departments.decide', ['id' => $d->id]) }}">@csrf
                    <button name="decision" value="approve" class="user-dashboard__button user-dashboard__button--primary">تأیید</button>
                    <button name="decision" value="reject" class="user-dashboard__button user-dashboard__button--quiet">رد</button>
                </form>
                @endif
            </div>
        @endforeach
        <p>تأییدشده: {{ $departments->pluck('name')->implode('، ') ?: '—' }}</p>
        <form method="post" action="{{ route('governance.departments.store') }}" class="workbench__item workbench__item--role">
            @csrf
            <input type="text" name="name" maxlength="160" placeholder="نام دپارتمان / زیرگروه" required>
            <select name="parent_id"><option value="">سطح بالا</option>
                @foreach($departments as $d)<option value="{{ $d->id }}">زیرمجموعه: {{ $d->name }}</option>@endforeach
            </select>
            <button type="submit" class="user-dashboard__button user-dashboard__button--primary">{{ $isAdmin ? 'ایجاد' : 'ثبت پیشنهاد' }}</button>
        </form>
    </section>

    @if($isAdmin)
    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">مسئولیت‌ها</span><h2>مسئولیت اصلی و فرعی</h2>
            <p>هر فرد دقیقاً یک مسئولیت اصلی دارد (ثبت دوباره آن را جایگزین می‌کند). هیچ‌کس نمی‌تواند هم‌زمان دو پست مدیر ارشد داشته باشد.</p></div></div>
        <form method="post" action="{{ route('governance.responsibilities.store') }}" class="workbench__item workbench__item--role">
            @csrf
            <input type="text" name="mobile" placeholder="موبایل کاربر" required>
            <input type="text" name="title" maxlength="160" placeholder="عنوان مسئولیت" required>
            <select name="department_id"><option value="">بدون دپارتمان</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select>
            <select name="kind"><option value="primary">اصلی</option><option value="secondary">فرعی</option></select>
            <label><input type="checkbox" name="senior" value="1"> پست مدیر ارشد</label>
            <button type="submit" class="user-dashboard__button user-dashboard__button--primary">ثبت</button>
        </form>
        @foreach($responsibilities as $r)
            <div class="workbench__item workbench__item--role">
                <span>{{ $r->user_name }} ({{ $r->mobile }}) — {{ $r->kind === 'primary' ? 'اصلی' : 'فرعی' }}: {{ $r->title }}{{ $r->department ? ' / '.$r->department : '' }}{{ $r->senior_slot ? ' ★ مدیر ارشد' : '' }}</span>
                @if($r->kind === 'secondary')
                <form method="post" action="{{ route('governance.responsibilities.remove', ['id' => $r->id]) }}">@csrf<button class="user-dashboard__button user-dashboard__button--quiet">حذف</button></form>
                @endif
            </div>
        @endforeach
    </section>

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">چرخه حساب</span><h2>تعلیق، حذف، بازیابی و برکناری</h2>
            <p>هیچ داده‌ای از این مسیر امحا نمی‌شود. برکناری، فرد را به مشتری عادی برمی‌گرداند و خریدها و سوابق او را حفظ می‌کند.</p></div></div>
        <form method="post" action="{{ route('governance.accounts.act') }}" class="workbench__item workbench__item--role">
            @csrf
            <input type="text" name="mobile" placeholder="موبایل کاربر" required>
            <select name="action">
                <option value="suspend">تعلیق حساب</option><option value="reinstate">بازیابی/رفع تعلیق</option>
                <option value="request_deletion">درخواست حذف (با مهلت بازیابی)</option><option value="cancel_deletion">لغو درخواست حذف</option>
                <option value="hold">ثبت توقف حذف (بدهی/تعهد باز)</option><option value="release_hold">رفع توقف حذف</option>
                <option value="dismiss">برکناری (بازگشت به مشتری عادی)</option>
            </select>
            <input type="text" name="reason" maxlength="250" placeholder="دلیل (برای اغلب عملیات الزامی)">
            <button type="submit" class="user-dashboard__button user-dashboard__button--primary" onclick="return confirm('این عملیات ثبت و در ممیزی نگهداری می‌شود. ادامه می‌دهید؟')">اجرا</button>
        </form>
        @foreach($deletionQueue as $u)
            <div class="workbench__item workbench__item--role"><span>{{ $u->name }} ({{ $u->mobile }}) — پایان مهلت: {{ \Illuminate\Support\Carbon::parse($u->deletion_effective_at)->format('Y-m-d') }}{{ $u->deletion_hold_reason ? ' — متوقف: '.$u->deletion_hold_reason : '' }}</span></div>
        @endforeach
    </section>
    @endif
</div>
@endsection
