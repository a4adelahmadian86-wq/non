@extends('layouts.app')
@section('content')
@php($money = static fn (int $rials) => number_format($rials / 10, $rials % 10 ? 1 : 0).' تومان')
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">سبد خرید</span><h1>مرور سفارش و تسویه</h1><p><span class="store-cart-count" data-cart-count>{{ number_format($cart['count'] ?? 0) }} قلم</span></p></div>
      <a class="store-outline-btn" href="{{ route('store') }}"><i class="fa-solid fa-arrow-right"></i> ادامه خرید</a>
    </div>

    @if(session('status'))
      <div class="store-alert success"><i class="fa-solid fa-circle-check"></i>{{ session('status') }}</div>
    @endif
    @if($errors->any())
      <div class="store-alert error" role="alert"><i class="fa-solid fa-triangle-exclamation"></i>{{ $errors->first() }}</div>
    @endif

    @if(empty($cart['items']) && empty($cart['unavailable']))
      <div class="store-empty-state">
        <i class="fa-solid fa-cart-shopping"></i>
        <h2>سبد خرید خالی است</h2>
        <p>از فروشگاه محصول اضافه کنید.</p>
        <a class="store-primary-btn" href="{{ route('store') }}">مشاهده فروشگاه</a>
      </div>
    @else
      <div class="store-cart-grid">
        <div class="store-cart-feedback" role="status" aria-live="polite" aria-atomic="true" hidden></div>
        <div class="store-cart-list">
          @foreach($cart['unavailable'] as $item)
            <div class="store-cart-row" data-product="{{ $item['product_id'] }}" data-unavailable>
              <div>
                <strong>محصول ناموجود</strong>
                <small>برای ادامه، این مورد را از سبد حذف کنید.</small>
              </div>
              <div class="store-qty">
                <button type="button" data-cart-action="remove" aria-label="حذف محصول ناموجود از سبد">حذف</button>
              </div>
            </div>
          @endforeach
          @foreach($cart['items'] as $item)
            <div class="store-cart-row" data-product="{{ $item['product_id'] }}">
              <div>
                <strong>{{ $item['title'] }}</strong>
                <small>{{ $money($item['unit_price_rials']) }} برای هر عدد</small>
              </div>
              <div class="store-qty">
                <button type="button" data-cart-action="minus" aria-label="کاهش تعداد {{ $item['title'] }}">−</button>
                <b aria-live="polite">{{ $item['quantity'] }}</b>
                <button type="button" data-cart-action="plus" aria-label="افزایش تعداد {{ $item['title'] }}">+</button>
                <button type="button" data-cart-action="remove" title="حذف" aria-label="حذف {{ $item['title'] }} از سبد">حذف</button>
              </div>
              <strong>{{ $money($item['line_total_rials']) }}</strong>
            </div>
          @endforeach
        </div>

        <aside class="store-cart-summary">
          <strong style="display:block;margin-bottom:10px">خلاصه سفارش</strong>
          <div class="store-summary-line"><span>جمع کالاها</span><span data-cart-subtotal>{{ $money($cart['subtotal_rials']) }}</span></div>
          <div class="store-summary-line"><span>تخفیف</span><span data-cart-discount>{{ $money($cart['discount_rials']) }}</span></div>
          <div class="store-summary-line"><span>مالیات و عوارض</span><span data-cart-tax>{{ $money($cart['tax_rials']) }}</span></div>
          <div class="store-summary-line total"><span>قابل پرداخت</span><strong data-cart-total aria-live="polite">{{ $money($cart['total_rials']) }}</strong></div>

          <form method="post" action="{{ route('cart.coupon') }}" class="store-coupon">
            @csrf
            <input name="code" value="{{ $cart['coupon_code'] ?? '' }}" aria-label="کد تخفیف" maxlength="40" placeholder="کد تخفیف" @if(!empty($cart['coupon_code'])) readonly @endif>
            @if(!empty($cart['coupon_code']))
              <button type="submit" formaction="{{ route('cart.coupon.clear') }}" formmethod="post">حذف</button>
            @else
              <button type="submit">اعمال</button>
            @endif
          </form>

          <form method="post" action="{{ route('cart.checkout') }}" class="store-checkout-form">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <input type="hidden" name="checkout_fingerprint" value="{{ $cart['checkout_fingerprint'] }}">
            <label><input type="checkbox" name="accept_terms" value="1" required> قوانین خرید دیجیتال را می‌پذیرم.</label>
            <button type="submit" @disabled($cart['unavailable'] || ! $cart['items'])>{{ $cart['total_rials'] === 0 ? 'دریافت رایگان' : 'ادامه به پرداخت' }}</button>
          </form>
        </aside>
      </div>
    @endif

    @if(isset($recent) && $recent->count())
      <div class="store-recent">
        <h3>اخیراً دیده‌شده</h3>
        <div class="store-recent-grid">
          @foreach($recent as $p)
            <a href="{{ route('store.product',$p->slug) }}">{{ $p->title }}</a>
          @endforeach
        </div>
      </div>
    @endif
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261110livecart1">
@endpush
@push('scripts')
<script>
(()=>{
  const csrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
  async function call(url,body){
    const r=await fetch(url,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify(body||{})});
    const j=await r.json(); if(!r.ok) throw new Error(j.message||'خطا در سبد'); return j;
  }
  const formatMoney=value=>new Intl.NumberFormat('fa-IR').format(Number(value)||0)+' تومان';
  const checkout=document.querySelector('.store-checkout-form');
  const submit=checkout?.querySelector('button[type="submit"]');
  checkout?.addEventListener('submit',()=>{ submit.disabled=true; });
  window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
  const updateSummary=payload=>{
    const subtotal=document.querySelector('[data-cart-subtotal]');
    const discount=document.querySelector('[data-cart-discount]');
    const tax=document.querySelector('[data-cart-tax]');
    const total=document.querySelector('[data-cart-total]');
    const count=document.querySelector('[data-cart-count]');
    if(subtotal)subtotal.textContent=formatMoney(payload.subtotal_toman);
    if(discount)discount.textContent=formatMoney(payload.discount_toman);
    if(tax)tax.textContent=formatMoney(payload.tax_toman);
    if(total)total.textContent=formatMoney(payload.total_toman);
    if(count)count.textContent=new Intl.NumberFormat('fa-IR').format(payload.count||0)+' قلم';
    if(checkout) {
      checkout.elements.checkout_fingerprint.value=payload.checkout_fingerprint;
      checkout.elements.accept_terms.checked=false;
      submit.textContent=payload.total_rials===0?'دریافت رایگان':'ادامه به پرداخت';
      submit.disabled=!!payload.unavailable?.length||!payload.items?.length;
    }
    window.FarastCart?.render(payload);
  };
  const feedback=document.querySelector('.store-cart-feedback');
  const showFeedback=(message)=>{
    if(!feedback)return;
    feedback.hidden=false;
    feedback.textContent=message;
    feedback.classList.add('is-error');
  };
  document.querySelectorAll('.store-cart-row').forEach(row=>row.addEventListener('click',async e=>{
    const b=e.target.closest('[data-cart-action]'); if(!b||b.disabled) return;
    const id=row.dataset.product; const action=b.dataset.cartAction;
    if(action==='remove'&&!window.confirm('این محصول از سبد خرید حذف شود؟'))return;
    const controls=document.querySelectorAll('button[data-cart-action],.store-coupon button');
    controls.forEach(control=>{control.disabled=true;});
    if(submit)submit.disabled=true;
    if(feedback){feedback.hidden=true;feedback.textContent='';}
    try{
      const payload=action==='remove'
        ? await call('/cart/products/'+id+'/remove')
        : await call('/cart/products/'+id+'/update',{quantity:Math.max(0,Number(row.querySelector('.store-qty b').textContent||1)+(action==='plus'?1:-1))});
      const item=(payload.items||[]).find(entry=>String(entry.product_id)===String(id));
      const previousCoupon=document.querySelector('.store-coupon input[name="code"]')?.defaultValue||'';
      if((payload.coupon_code||'')!==previousCoupon){location.reload();return;}
      if(action==='remove'||!item){
        row.remove();
        if(!document.querySelector('.store-cart-row')){location.reload();return;}
      }
      if(document.querySelectorAll('.store-cart-row').length!==payload.items.length+payload.unavailable.length){location.reload();return;}
      for(const item of payload.items){
        const row=document.querySelector('.store-cart-row[data-product="'+Number(item.product_id)+'"]');
        if(!row||row.hasAttribute('data-unavailable')){location.reload();return;}
        row.querySelector('.store-qty b').textContent=item.quantity;
        const unit=row.querySelector('div small');
        if(unit)unit.textContent=formatMoney(item.unit_price_toman)+' برای هر عدد';
        const line=row.querySelector(':scope > strong:last-child');
        if(line)line.textContent=formatMoney(item.line_total_toman);
      }
      updateSummary(payload);
      if(feedback){feedback.hidden=false;feedback.classList.remove('is-error');feedback.textContent='سبد خرید به‌روز شد.';}
    }catch(err){
      showFeedback('به‌روزرسانی سبد انجام نشد. صفحه را تازه‌سازی کنید یا دوباره تلاش کنید.');
    }finally{
      controls.forEach(control=>{control.disabled=false;});
    }
  }));
})();
</script>
@endpush
