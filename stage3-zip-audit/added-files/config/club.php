<?php

/**
 * باشگاه مشتریان فراست. همه مقدارها پیش‌فرض پیشنهادی‌اند و بدون تغییر کد قابل تنظیم‌اند.
 * فراکوین (Faracoin) واحد اعتبار هدیه است: هر فراکوین = 1000 تومان = 10000 ریال.
 * موجودی به ریال ذخیره می‌شود تا هر مبلغ سفارش دقیق پوشش داده شود؛ فراکوین فقط واحد نمایش و محاسبه است.
 */
return [
    'rials_per_faracoin' => 10000,

    // حداقل مبلغ باقی‌مانده برای پرداخت با درگاه (حداقل زرین‌پال: 10000 ریال).
    'min_gateway_rials' => 10000,

    // سطح‌ها بر اساس مجموع پرداخت نقدی (ریال) در خرید فروشگاه؛ درصد بازگشت روی مبلغ نقدی هر خرید.
    'tiers' => [
        ['key' => 'bronze', 'label' => 'برنزی', 'min_spend_rials' => 0, 'cashback_percent' => 1],
        ['key' => 'silver', 'label' => 'نقره‌ای', 'min_spend_rials' => 10000000, 'cashback_percent' => 2],
        ['key' => 'gold', 'label' => 'طلایی', 'min_spend_rials' => 50000000, 'cashback_percent' => 3],
    ],

    // دعوت دوستان: پاداش پس از «اولین خرید نقدی» دوست دعوت‌شده پرداخت می‌شود (ضد سوءاستفاده).
    'referral' => [
        'referrer_faracoin' => 3,
        'referred_faracoin' => 2,
        'min_cash_rials' => 200000,
    ],

    // ماموریت‌ها: فقط بر اساس وضعیت واقعی در دیتابیس تأیید می‌شوند؛ ادعای کاربر کافی نیست.
    'missions' => [
        ['key' => 'complete_profile', 'title' => 'تکمیل پروفایل (نام و ایمیل)', 'faracoin' => 1, 'period' => 'once', 'check' => 'profile_complete'],
        ['key' => 'verify_mobile', 'title' => 'تأیید شماره موبایل', 'faracoin' => 1, 'period' => 'once', 'check' => 'mobile_verified'],
        ['key' => 'first_purchase', 'title' => 'اولین خرید از فروشگاه', 'faracoin' => 2, 'period' => 'once', 'check' => 'purchases:1'],
        ['key' => 'third_purchase', 'title' => 'سومین خرید', 'faracoin' => 3, 'period' => 'once', 'check' => 'purchases:3'],
        ['key' => 'tenth_purchase', 'title' => 'دهمین خرید', 'faracoin' => 10, 'period' => 'once', 'check' => 'purchases:10'],
        ['key' => 'first_referral', 'title' => 'اولین دعوت موفق', 'faracoin' => 3, 'period' => 'once', 'check' => 'referrals:1'],
        ['key' => 'monthly_buyer', 'title' => 'خرید فعال این ماه', 'faracoin' => 1, 'period' => 'monthly', 'check' => 'purchases_month:1'],
    ],

    // آزادسازی اعتبار رزروشده سفارش‌های رهاشده پس از این تعداد ساعت.
    'release_stale_after_hours' => 24,
];
