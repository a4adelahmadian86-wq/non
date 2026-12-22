@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/user-dashboard.css') }}?v=20261107a">
@endpush

@section('content')
<div class="container user-dashboard" dir="rtl">
    <header class="user-dashboard__hero">
        <div>
            <span class="user-dashboard__eyebrow"><i class="fa-solid fa-sitemap"></i> نمای متنی داشبورد</span>
            <h1>نقشه صفحات، دسترسی و چارت سازمانی</h1>
            <p>همه صفحات منوی داشبورد، وضعیت ساخت آن‌ها، نزدیک‌ترین صفحه موجود برای ورودی‌های ناقص، گروه‌های قابل ادغام و خلاصه دسترسی مؤثر همین حساب.</p>
        </div>
    </header>

    <section class="user-dashboard__panel" aria-label="هشدار تفسیر">
        <h2>این صفحه چه چیزی را ادعا می‌کند؟</h2>
        <p>این نقشه فقط <strong>معماری فعلی پیاده‌سازی‌شده در کد</strong> را توصیف می‌کند. هیچ ادعایی درباره انطباق آن با مدل ذهنی یا چارت سازمانی موردنظر مالک محصول ندارد؛ چنین انطباقی فقط پس از تصویب چارت و قواعد دسترسی مالک قابل سنجش و اصلاح است. هیچ قابلیتی در این بررسی حذف نشده است.</p>
        <p>جمع‌بندی صفحات منو: {{ $counts['total'] }} ورودی، {{ $counts['active'] }} فعال، {{ $counts['planned'] }} برنامه‌ریزی‌شده (بدون صفحه مستقل).</p>
    </section>

    <section class="user-dashboard__panel" aria-label="دسترسی مؤثر من">
        <h2>دسترسی مؤثر حساب شما</h2>
        <dl>
            <dt>نقش قدیمی (users.role)</dt>
            <dd>{{ $summary['legacy_role'] ?: '—' }} @if($summary['access_control_managed'])<span>(تحت مدیریت دسترسی؛ انتساب‌های فعال مبنای دامنه‌اند)</span>@endif</dd>
            <dt>کلیدهای نقش مؤثر در داشبورد</dt>
            <dd>{{ $summary['dashboard_role_keys'] ? implode('، ', $summary['dashboard_role_keys']) : 'هیچ‌کدام' }}</dd>
            <dt>دامنه مؤثر</dt>
            <dd>{{ $summary['effective_scope'] }}</dd>
            <dt>سازمان شما</dt>
            <dd>@if($summary['organization']){{ $summary['organization']['name'] }} ({{ $summary['organization']['slug'] }} · {{ $summary['organization']['status'] }})@else ثبت نشده است @endif</dd>
            <dt>شناسه سازمان‌های قابل مشاهده</dt>
            <dd>{{ is_array($summary['effective_organization_ids']) ? (implode('، ', $summary['effective_organization_ids']) ?: 'هیچ‌کدام') : $summary['effective_organization_ids'] }}</dd>
            <dt>شناسه تیم‌های قابل مشاهده</dt>
            <dd>{{ is_array($summary['effective_team_ids']) ? (implode('، ', $summary['effective_team_ids']) ?: 'از انتساب تیمی مشخص نشده؛ از سرپرستی/عضویت تیمی می‌آید') : $summary['effective_team_ids'] }}</dd>
            <dt>کاربران قابل مشاهده در کنسول</dt>
            <dd>{{ $summary['visible_users'] }}</dd>
            <dt>تیم‌های قابل مشاهده در کنسول</dt>
            <dd>{{ $summary['visible_teams'] }}</dd>
            <dt>سازمان‌های قابل مشاهده در کنسول</dt>
            <dd>{{ $summary['visible_organizations'] }}</dd>
            <dt>بخش‌های کنسول مجاز</dt>
            <dd>{{ $summary['allowed_sections'] ? implode('، ', $summary['allowed_sections']) : 'هیچ‌کدام' }}</dd>
        </dl>

        <h3>انتساب نقش‌های فعال</h3>
        @forelse($summary['assignments'] as $assignment)
            <p>{{ $assignment->role_name }} ({{ $assignment->role_key }}) — دامنه: {{ $assignment->scope }}@if($assignment->organization_id) · سازمان: {{ $assignment->organization_id }}@endif @if($assignment->team_id) · تیم: {{ $assignment->team_id }}@endif @if($assignment->expires_at) · انقضا: {{ $assignment->expires_at }}@endif</p>
        @empty
            <p>انتساب نقش سفارشی فعالی برای این حساب ثبت نشده است؛ مجوزها از نقش قدیمی می‌آیند.</p>
        @endforelse

        <h3>مجوزهای مستقیم فعال</h3>
        @forelse($summary['grants'] as $grant)
            <p>{{ $grant->permission_key }} — {{ $grant->effect === 'deny' ? 'ردّ' : 'اعطا' }} در دامنه {{ $grant->scope }}@if($grant->organization_id) · سازمان: {{ $grant->organization_id }}@endif @if($grant->team_id) · تیم: {{ $grant->team_id }}@endif @if($grant->expires_at) · انقضا: {{ $grant->expires_at }}@endif</p>
        @empty
            <p>مجوز مستقیم فعالی برای این حساب ثبت نشده است.</p>
        @endforelse

        <h3>تیم‌ها</h3>
        @forelse($summary['teams'] as $team)
            <p>{{ $team['name'] }} — نقش عضویت: {{ $team['role'] }}@if($team['managerial']) (مدیریتی)@endif</p>
        @empty
            <p>عضویت تیمی ثبت نشده است.</p>
        @endforelse
        @if($summary['supervised_teams'])
            <p>تیم‌های تحت سرپرستی مستقیم: {{ implode('، ', $summary['supervised_teams']) }}</p>
        @endif

        <h3>مسئولیت‌های حاکمیتی (چارت دپارتمان)</h3>
        @forelse($summary['responsibilities'] as $responsibility)
            <p>{{ $responsibility->kind === 'primary' ? 'اصلی' : 'فرعی' }}: {{ $responsibility->title }}@if($responsibility->department_name) · {{ $responsibility->department_name }}@endif @if($responsibility->senior_slot) · سمت ارشد@endif</p>
        @empty
            <p>مسئولیت دپارتمانی برای این حساب ثبت نشده است.</p>
        @endforelse

        <h3>مجوزهای فعال این حساب</h3>
        <p>{{ $summary['allowed_permissions'] ? implode('، ', $summary['allowed_permissions']) : 'هیچ مجوز فعالی محاسبه نشد.' }}</p>
    </section>

    <section class="user-dashboard__panel" aria-label="معماری فعلی دسترسی">
        <h2>معماری فعلی پیاده‌سازی‌شده</h2>
        <ul>
            @foreach($architecture as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
        <h3>شکاف‌ها و ناهماهنگی‌های شناخته‌شده</h3>
        <ul>
            @foreach($gaps as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    </section>

    @foreach($groups as $group)
        <section class="user-dashboard__panel" aria-label="{{ $group['label'] }}">
            <h2><i class="fa-solid {{ $group['icon'] }}"></i> {{ $group['label'] }}</h2>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>صفحه</th>
                            <th>وضعیت</th>
                            <th>مسیر</th>
                            <th>درگاه دسترسی</th>
                            <th>ادغام / معادل موجود و بخش ناقص</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($group['items'] as $item)
                            <tr>
                                <td>
                                    @if($item['href'])
                                        <a href="{{ $item['href'] }}">{{ $item['label'] }}</a>
                                    @else
                                        {{ $item['label'] }}
                                    @endif
                                    <small>({{ $item['key'] }})</small>
                                </td>
                                <td>
                                    @if($item['status'] === 'active')
                                        فعال
                                    @elseif($item['status'] === 'planned')
                                        برنامه‌ریزی‌شده — صفحه ندارد
                                    @else
                                        مسیر یافت نشد
                                    @endif
                                </td>
                                <td>
                                    @if($item['uri'])
                                        <code>{{ $item['uri'] }}</code> <small>({{ $item['route'] }})</small>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ $item['gate'] }}</td>
                                <td>
                                    @if($item['merge_group'])
                                        <div>{{ $item['merge_group'] }}</div>
                                    @endif
                                    @if($item['equivalent'])
                                        <div>
                                            @if($item['equivalent']['href'])
                                                <a href="{{ $item['equivalent']['href'] }}">{{ $item['equivalent']['label'] }}</a>
                                            @else
                                                {{ $item['equivalent']['label'] }}
                                            @endif
                                            — {{ $item['equivalent']['note'] }}
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
</div>
@endsection
