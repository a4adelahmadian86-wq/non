<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CustomerClubService;
use App\Services\GiftCreditService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClubController extends Controller
{
    public function __construct(private readonly CustomerClubService $club, private readonly GiftCreditService $credit)
    {
    }

    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($this->club->ready(), 503, 'باشگاه مشتریان هنوز راه‌اندازی نشده است؛ migration را اجرا کنید.');

        return view('club', [
            'balance' => $this->credit->balance($user->id),
            'tier' => $this->club->tier($user->id),
            'profile' => $this->club->profile($user),
            'missions' => $this->club->missionsFor($user),
            'history' => DB::table('gift_credit_entries')->where('user_id', $user->id)->orderByDesc('id')->limit(30)->get(),
            'club' => $this->club,
            'readerTier' => app(\App\Services\ReaderAccessService::class)->tierFor($user),
        ]);
    }

    public function claim(Request $request, string $mission): RedirectResponse
    {
        $this->club->claim($request->user(), $mission);

        return redirect()->route('club.show')->with('status', 'پاداش ماموریت به اعتبار هدیه شما اضافه شد.');
    }

    /** لینک دعوت: کد در نشست ذخیره می‌شود و هنگام ساخت حساب جدید اعمال می‌شود. */
    public function referral(Request $request, string $code): RedirectResponse
    {
        $request->session()->put('club_ref', strtoupper(substr(trim($code), 0, 12)));

        return redirect('/')->with('status', 'دعوت‌نامه ثبت شد؛ پس از ساخت حساب و اولین خرید، هدیه شما فعال می‌شود.');
    }

    public function applyToOrder(Request $request, Order $order): RedirectResponse
    {
        $applied = $this->credit->applyToOrder($request->user(), $order);

        return redirect()->route('checkout', $order)->with('status', 'اعتبار هدیه به مبلغ '.number_format(intdiv($applied, 10)).' تومان روی سفارش اعمال شد.');
    }

    public function removeFromOrder(Request $request, Order $order): RedirectResponse
    {
        $this->credit->removeFromOrder($request->user(), $order);

        return redirect()->route('checkout', $order)->with('status', 'اعتبار هدیه از سفارش برداشته شد.');
    }
}
