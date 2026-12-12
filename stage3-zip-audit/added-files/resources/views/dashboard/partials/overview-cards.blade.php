@php($__cards = app(\App\Services\DashboardOverviewService::class)->cardsFor(auth()->user()))
@if(count($__cards) > 0)
<section class="dash-cards" aria-label="خلاصه وضعیت شما">
    @foreach($__cards as $__card)
        @php($__tag = $__card['href'] ? 'a' : 'div')
        <{{ $__tag }} @if($__card['href']) href="{{ $__card['href'] }}" @endif class="dash-card dash-card--{{ $__card['tone'] }}">
            <span class="dash-card__icon"><i class="fa-solid {{ $__card['icon'] }}" aria-hidden="true"></i></span>
            <span class="dash-card__label">{{ $__card['label'] }}</span>
            <strong class="dash-card__value">{{ $__card['value'] }}</strong>
            <small class="dash-card__hint">{{ $__card['hint'] }}</small>
        </{{ $__tag }}>
    @endforeach
</section>
@endif
