@extends('emails.layout')

@section('content')
    <h1>رسید خرید از فروشگاه فراست</h1>
    <p>سلام {{ $name }}، خرید شما در کتابخانه فعال شد.</p>
    <div class="meta">
        <div>شماره سفارش <b dir="ltr">{{ $orderId }}</b></div>
        <div>مبلغ پرداختی <b dir="ltr">{{ number_format($amountRials / 10, $amountRials % 10 ? 1 : 0) }}</b> تومان</div>
        <div>زمان پرداخت <span dir="ltr">{{ $paidAt }}</span></div>
    </div>
    <p><a class="btn" href="{{ $libraryUrl }}">مشاهده خرید در کتابخانه</a></p>
@endsection
