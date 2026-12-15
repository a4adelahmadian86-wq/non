<?php

namespace App\Http\Controllers;

use App\Models\StoreProduct;
use App\Services\AuthorizationService;
use App\Services\StoreCouponMarginPolicy;
use App\Services\StorePriceProposalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InstructorCoursePricingController extends Controller
{
    public function edit(StoreProduct $product, AuthorizationService $authorization, StorePriceProposalService $proposals)
    {
        abort_unless($product->type === 'course', 404);
        abort_unless($authorization->allows(request()->user(), 'courses.pricing.manage'), 403);

        $preview = $proposals->preview($product);
        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';

        return view('instructor.courses.pricing', compact('product', 'preview', 'routePrefix'));
    }

    public function update(
        Request $request,
        StoreProduct $product,
        AuthorizationService $authorization,
        StoreCouponMarginPolicy $marginPolicy,
    ) {
        abort_unless($product->type === 'course', 404);
        abort_unless($authorization->allows($request->user(), 'courses.pricing.manage'), 403);

        $data = $request->validate([
            'price_rials' => 'required|integer|min:0|max:999999999999',
        ]);

        DB::transaction(function () use ($product, $data, $request, $marginPolicy): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedProduct->status === 'draft', 409, 'قیمت دوره منتشرشده باید از مسیر پیشنهاد قیمت و تأیید بارگذار تغییر کند.');
            $price = (int) $data['price_rials'];

            if ($lockedProduct->cost_price_rials !== null) {
                $cost = (int) $lockedProduct->cost_price_rials;
                abort_if($price < $cost, 422, 'قیمت پایه نمی‌تواند از بهای تمام‌شده کمتر باشد.');
                $requiredMargin = $marginPolicy->minimumMargin($lockedProduct, $price);
                abort_if(($price - $cost) < $requiredMargin, 422, 'قیمت پایه با حداقل حاشیه سود ثبت‌شده محصول سازگار نیست.');
            }

            $lockedProduct->price_rials = $price;
            if ($lockedProduct->compare_at_price_rials !== null
                && (int) $lockedProduct->compare_at_price_rials <= $price) {
                $lockedProduct->compare_at_price_rials = null;
            }
            $lockedProduct->save();

            app(\App\Services\AuditEventService::class)->record(
                'store.course.base_price_updated',
                $request->user()->id,
                null,
                'store_product',
                $lockedProduct->id,
                ['price_rials' => $price, 'course_id' => $lockedProduct->course?->id],
                'course_pricing'
            );
        }, 3);

        return back()->with('status', 'قیمت پایه دوره ذخیره شد؛ محاسبه مبلغ نهایی سفارش و تخفیف‌ها همچنان از موتور مرکزی انجام می‌شود.');
    }
}
