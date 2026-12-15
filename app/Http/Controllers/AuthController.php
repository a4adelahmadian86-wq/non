<?php

namespace App\Http\Controllers;

use App\Models\EmailOtpChallenge;
use App\Models\EditorSession;
use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\EmailService;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function showLogin(Request $request)
    {
        if ($request->query('continue')) {
            $request->session()->put('url.intended', $request->query('continue'));
        }

        return view('auth.login', ['continueUrl' => $request->query('continue')]);
    }

    public function phoneContinue(Request $request)
    {
        $phone = $this->validatedPhone($request);
        $request->session()->forget(['register.mobile', 'register.verified', 'register.verified_mobile', 'register.verified_at', 'register.staff_activation']);
        $user = User::where('mobile', $phone)->first();

        if ($user && $user->is_blocked) {
            throw ValidationException::withMessages(['mobile' => 'حساب کاربری شما غیرفعال شده است.']);
        }

        $request->session()->put('login.phone', $phone);

        if ($user && $user->password && $user->is_verified) {
            return response()->json(['ok' => true, 'next' => route('login.password')]);
        }

        // A manager-created account already owns this unique mobile number.
        // Verify that number in-place; never create a duplicate customer row.
        $request->session()->put('register.mobile', $phone);
        $request->session()->put('register.staff_activation', (bool) $user);
        $this->issueSmsOtp($phone, app(SmsService::class));

        return response()->json(['ok' => true, 'next' => route('register'), 'mode' => $user ? 'activate' : 'register']);
    }

    public function requestOtp(Request $request, SmsService $sms)
    {
        $phone = $this->validatedPhone($request);
        $request->session()->forget(['register.verified', 'register.verified_mobile', 'register.verified_at']);

        if (User::where('mobile', $phone)->exists()) {
            throw ValidationException::withMessages(['mobile' => 'این شماره دارای حساب است. رمز عبور خود را وارد کنید.']);
        }

        $request->session()->put('register.mobile', $phone);
        $this->issueSmsOtp($phone, $sms);

        return response()->json(['ok' => true, 'message' => 'کد تأیید برای ساخت حساب ارسال شد.']);
    }

    public function verifyRegistrationOtp(Request $request)
    {
        $phone = $request->session()->get('register.mobile');
        abort_unless($phone, 422, 'فرآیند ثبت‌نام پیدا نشد.');
        $this->consumeSmsOtp($phone, (string) $request->input('code'));
        $request->session()->put('register.verified', true);
        $request->session()->put('register.verified_mobile', $phone);
        $request->session()->put('register.verified_at', now()->timestamp);

        return redirect()->route('register');
    }

    public function registerForm(Request $request)
    {
        $phone = $request->session()->get('register.mobile');

        if (! $phone) {
            return redirect()->route('login');
        }

        return view('auth.register', [
            'phone' => $phone,
            'verified' => $this->isPhoneVerified($request, 'register', (string) $phone),
        ]);
    }

    public function registerStore(Request $request, EmailService $emailService)
    {
        $phone = $request->session()->get('register.mobile');
        abort_unless($phone && $this->isPhoneVerified($request, 'register', (string) $phone), 403, 'ابتدا همین شماره موبایل را تأیید کنید.');

        $existingUser = User::where('mobile', $phone)->first();
        $isStaffActivation = (bool) $request->session()->get('register.staff_activation', false);
        if ($existingUser && ! $isStaffActivation) {
            return redirect()->route('login')->with('warning', 'این شماره قبلاً دارای حساب است.');
        }
        abort_if($isStaffActivation && ! $existingUser, 409, 'حساب کارمندی برای این شماره پیدا نشد.');

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'email' => ['nullable', 'email', 'max:255', $existingUser ? 'unique:users,email,'.$existingUser->id : 'unique:users,email'],
        ], [
            'name.required' => 'نام و نام خانوادگی را وارد کنید.',
            'password.min' => 'رمز عبور باید حداقل ۸ کاراکتر باشد.',
            'password.confirmed' => 'تکرار رمز عبور با رمز یکسان نیست.',
            'email.email' => 'ایمیل معتبر نیست.',
            'email.unique' => 'این ایمیل قبلاً ثبت شده است.',
        ]);

        if ($existingUser) {
            abort_if($existingUser->is_blocked, 403, 'حساب کاربری شما غیرفعال است.');
            $user = DB::transaction(function () use ($existingUser, $data): User {
                $user = User::query()->whereKey($existingUser->id)->lockForUpdate()->firstOrFail();
                abort_if($user->password && $user->is_verified, 409, 'برای این حساب قبلاً رمز عبور تعیین شده است.');
                $user->password = $data['password'];
                $user->is_verified = true;
                if (blank($user->name)) {
                    $user->name = $data['name'];
                }
                if (blank($user->email) && ! empty($data['email'])) {
                    $user->email = $data['email'];
                }
                $user->save();

                return $user;
            }, 3);
        } else {
            $user = DB::transaction(function () use ($data, $phone): User {
                $user = User::create([
                    'name' => $data['name'],
                    'mobile' => $phone,
                    'email' => $data['email'] ?? null,
                    'password' => $data['password'],
                    'role' => 'user',
                    'is_verified' => true,
                    'is_blocked' => false,
                ]);
                $this->assignCustomerPrimaryResponsibility($user);

                return $user;
            }, 3);
        }

        try {
            $emailService->sendWelcome($user);
        } catch (\Throwable) {
            // ثبت‌نام نباید به خاطر ایمیل شکست بخورد
        }

        $request->session()->forget(['login.phone', 'register.mobile', 'register.verified', 'register.verified_mobile', 'register.verified_at', 'register.staff_activation']);
        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->put('farast.explicit_login', now()->timestamp);

        return redirect()->intended(route('editor'));
    }

    public function passwordForm(Request $request)
    {
        $phone = $request->session()->get('login.phone');

        if (! $phone) {
            return redirect()->route('login');
        }

        return view('auth.password', ['phone' => $phone]);
    }

    public function passwordLogin(Request $request)
    {
        $phone = (string) $request->session()->get('login.phone', '');
        abort_unless($phone !== '', 422);
        $data = $request->validate(['password' => ['required', 'string', 'max:4096']]);

        // A per-account + per-IP limiter complements the route/IP throttle and
        // prevents repeated guessing against one known phone number.
        $attemptKey = 'farast:login:password:'.hash('sha256', $phone.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($attemptKey, 5)) {
            $waitSeconds = RateLimiter::availableIn($attemptKey);
            throw ValidationException::withMessages([
                'password' => 'برای امنیت حساب، پس از '.$waitSeconds.' ثانیه دوباره تلاش کنید.',
            ]);
        }

        $user = User::where('mobile', $phone)->first();
        if (! $user || $user->is_blocked || ! $user->is_verified || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($attemptKey, 600);

            if ($user && \Illuminate\Support\Facades\Schema::hasTable('farast_security_events')) {
                DB::table('farast_security_events')->insert([
                    'user_id' => $user->id,
                    'event' => 'login_failed',
                    'ip' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 4000),
                    'meta' => json_encode(['reason' => 'invalid_credentials_or_blocked'], JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);
            }

            throw ValidationException::withMessages(['password' => 'اطلاعات ورود صحیح نیست. رمز عبور را بررسی کنید.']);
        }

        RateLimiter::clear($attemptKey);
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->put('farast.explicit_login', now()->timestamp);
        $request->session()->forget(['login.phone']);

        return redirect()->intended($user->isAdmin() ? route('admin.index') : route('editor'));
    }

    public function emailLoginForm(Request $request)
    {
        return view('auth.email-login', ['otpStep' => $request->session()->has('email_login.email')]);
    }

    public function requestEmailOtp(Request $request, EmailService $emailService)
    {
        $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = mb_strtolower(trim((string) $request->input('email')));
        $request->session()->forget(['email_login.user_id', 'email_login.mobile']);
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user || ! $user->email) {
            throw ValidationException::withMessages(['email' => 'این ایمیل در حساب کاربری شما ثبت نشده است.']);
        }

        $this->enforceOtpSendLimit('email', $email, 'email');
        $code = (string) random_int(100000, 999999);
        EmailOtpChallenge::where('email', $email)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        EmailOtpChallenge::create(['email' => $email, 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(3)]);
        $request->session()->put('email_login.email', $email);
        try {
            $emailService->sendOtp($email, $code, $user);
        } catch (\Throwable) {
            EmailOtpChallenge::where('email', $email)->whereNull('consumed_at')->delete();
            $request->session()->forget('email_login.email');

            throw ValidationException::withMessages([
                'email' => 'ارسال واقعی ایمیل از زیرساخت فعلی ممکن نیست. تنظیم عامل ایمیل محلی را بررسی کنید.',
            ]);
        }

        return response()->json(['ok' => true, 'message' => 'کد تأیید به ایمیل شما ارسال شد.']);
    }

    public function verifyEmailOtp(Request $request)
    {
        $email = $request->session()->get('email_login.email');
        abort_unless($email, 422, 'درخواست ایمیل پیدا نشد.');

        $result = DB::transaction(function () use ($email, $request) {
            $otp = EmailOtpChallenge::where('email', $email)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->latest()
                ->lockForUpdate()
                ->first();

            if (! $otp) {
                return ['error' => 'expired'];
            }
            if ($otp->attempts >= 5) {
                return ['error' => 'limit'];
            }

            $otp->increment('attempts');
            if (! Hash::check(trim((string) $request->input('code')), $otp->code_hash)) {
                return ['error' => 'invalid'];
            }

            $otp->update(['consumed_at' => now()]);
            $userId = User::whereRaw('LOWER(email) = ?', [$email])->value('id');

            return $userId ? ['user_id' => $userId] : ['error' => 'account_missing'];
        });

        if (($result['error'] ?? null) === 'limit') {
            abort(429, 'تعداد تلاش‌ها بیش از حد مجاز است.');
        }
        if (($result['error'] ?? null) === 'invalid') {
            abort(422, 'کد نادرست است.');
        }
        if (($result['error'] ?? null) === 'account_missing') {
            abort(404, 'حساب کاربری پیدا نشد.');
        }
        abort_unless(isset($result['user_id']), 422, 'کد منقضی شده است.');

        $request->session()->put('email_login.user_id', $result['user_id']);

        return redirect()->route('login.email.mobile');
    }

    public function emailMobileForm(Request $request)
    {
        $user = User::find($request->session()->get('email_login.user_id'));

        if (! $user) {
            return redirect()->route('login.email');
        }

        return view('auth.email-mobile', ['mobile' => $user->mobile, 'otpSent' => $request->session()->has('email_login.mobile')]);
    }

    public function requestEmailMobileOtp(Request $request, SmsService $sms)
    {
        $user = User::findOrFail($request->session()->get('email_login.user_id'));
        $phone = $this->normalizePhone((string) $request->input('mobile'));
        abort_unless(hash_equals($user->mobile, $phone), 422, 'شماره موبایل با حساب این ایمیل مطابقت ندارد.');
        $request->session()->put('email_login.mobile', $phone);
        $this->issueSmsOtp($phone, $sms);

        return response()->json(['ok' => true, 'message' => 'کد تأیید به شماره موبایل شما ارسال شد.']);
    }

    public function verifyEmailMobileOtp(Request $request)
    {
        $user = User::findOrFail($request->session()->get('email_login.user_id'));
        $phone = $request->session()->get('email_login.mobile');
        abort_unless($phone && hash_equals($user->mobile, $phone), 422);
        $this->consumeSmsOtp($phone, (string) $request->input('code'));

        if ($user->is_blocked) {
            abort(403);
        }

        if (! $user->is_verified) {
            $user->forceFill(['is_verified' => true])->save();
        }

        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->put('farast.explicit_login', now()->timestamp);
        $request->session()->forget(['email_login.email', 'email_login.user_id', 'email_login.mobile']);

        return redirect()->intended($user->isAdmin() ? route('admin.index') : route('editor'));
    }

    public function forgotPasswordForm(Request $request)
    {
        return view('auth.forgot-password', ['step' => $request->query('step', 'phone')]);
    }

    public function sendPasswordResetOtp(Request $request, SmsService $sms)
    {
        $phone = $this->validatedPhone($request);
        $request->session()->forget(['password_reset.verified', 'password_reset.verified_mobile', 'password_reset.verified_at']);

        if (! User::where('mobile', $phone)->exists()) {
            throw ValidationException::withMessages(['mobile' => 'حسابی با این شماره پیدا نشد.']);
        }

        $request->session()->put('password_reset.mobile', $phone);
        $this->issueSmsOtp($phone, $sms);

        return response()->json(['ok' => true, 'message' => 'کد بازیابی برای شما پیامک شد.']);
    }

    public function verifyPasswordResetOtp(Request $request)
    {
        $phone = $request->session()->get('password_reset.mobile');
        abort_unless($phone, 422);
        $this->consumeSmsOtp($phone, (string) $request->input('code'));
        $request->session()->put('password_reset.verified', true);
        $request->session()->put('password_reset.verified_mobile', $phone);
        $request->session()->put('password_reset.verified_at', now()->timestamp);

        return redirect()->route('password.reset');
    }

    public function resetPasswordForm(Request $request)
    {
        $phone = (string) $request->session()->get('password_reset.mobile', '');
        abort_unless($phone !== '' && $this->isPhoneVerified($request, 'password_reset', $phone), 403);

        return view('auth.reset-password');
    }

    public function resetPassword(Request $request, EmailService $emailService)
    {
        $phone = $request->session()->get('password_reset.mobile');
        abort_unless($phone && $this->isPhoneVerified($request, 'password_reset', (string) $phone), 403);
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'confirmed']]);
        $user = User::where('mobile', $phone)->firstOrFail();
        abort_if($user->is_blocked, 403, 'حساب کاربری شما غیرفعال است.');
        $user->update(['password' => $data['password'], 'is_verified' => true]);
        $user->setRememberToken(\Illuminate\Support\Str::random(60));
        $user->save();

        // A password reset is a high-risk credential change: revoke every prior
        // authenticated browser session before establishing the new session.
        if (\Illuminate\Support\Facades\Schema::hasTable('farast_account_sessions')) {
            DB::table('farast_account_sessions')
                ->where('user_id', $user->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        EditorSession::where('user_id', $user->id)->delete();
        if (\Illuminate\Support\Facades\Schema::hasTable('farast_security_events')) {
            DB::table('farast_security_events')->insert([
                'user_id' => $user->id,
                'event' => 'password_changed',
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 4000),
                'meta' => json_encode(['method' => 'verified_mobile_otp'], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        }
        app(\App\Services\NotificationService::class)->pushToUser(
            $user,
            'security_password_changed',
            'رمز عبور حساب شما تغییر کرد',
            'رمز عبور حساب فراست با موفقیت بازنشانی شد. اگر این کار توسط شما انجام نشده، حساب خود را بررسی کنید.',
            ['url' => route('platform.security')],
        );

        try {
            $emailService->sendPasswordChanged($user);
        } catch (\Throwable) {
        }

        $request->session()->forget(['password_reset.mobile', 'password_reset.verified', 'password_reset.verified_mobile', 'password_reset.verified_at']);
        Auth::login($user, false);
        $request->session()->regenerate();
        $request->session()->put('farast.explicit_login', now()->timestamp);

        return redirect()->intended($user->isAdmin() ? route('admin.index') : route('editor'))->with('status', 'رمز عبور با موفقیت تغییر کرد.');
    }

    public function logout(Request $request)
    {
        if ($request->user()) {
            EditorSession::where('user_id', $request->user()->id)->delete();

            if (\Illuminate\Support\Facades\Schema::hasTable('farast_account_sessions')) {
                DB::table('farast_account_sessions')
                    ->where('session_key', hash('sha256', $request->session()->getId()))
                    ->where('user_id', $request->user()->id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('farast_security_events')) {
                DB::table('farast_security_events')->insert([
                    'user_id' => $request->user()->id,
                    'event' => 'logout',
                    'ip' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 4000),
                    'meta' => json_encode([], JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);
            }
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    private function assignCustomerPrimaryResponsibility(User $user): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('roles')
            || ! \Illuminate\Support\Facades\Schema::hasTable('role_assignments')
            || ! \Illuminate\Support\Facades\Schema::hasColumn('role_assignments', 'active_primary_user_id')) {
            return;
        }
        $roleId = DB::table('roles')->where('key', 'user')->where('is_active', true)->value('id');
        if (! $roleId) {
            return;
        }
        DB::table('role_assignments')->insert([
            'user_id' => $user->id, 'role_id' => $roleId, 'scope' => 'own',
            'is_primary' => true, 'active_primary_user_id' => $user->id,
            'title' => 'مشتری عادی', 'starts_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function validatedPhone(Request $request): string
    {
        $phone = $this->normalizePhone((string) $request->input('mobile'));
        Validator::make(['mobile' => $phone], ['mobile' => ['required', 'regex:/^09\d{9}$/']], ['mobile.regex' => 'شماره موبایل معتبر نیست.'])->validate();

        return $phone;
    }

    private function normalizePhone(string $phone): string
    {
        return strtr(trim($phone), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٬' => '', ' ' => '', '-' => '', '‌' => '',
        ]);
    }

    private function isPhoneVerified(Request $request, string $flow, string $phone): bool
    {
        $verifiedPhone = (string) $request->session()->get($flow.'.verified_mobile', '');
        $verifiedAt = (int) $request->session()->get($flow.'.verified_at', 0);

        return $verifiedPhone !== ''
            && hash_equals($phone, $verifiedPhone)
            && $verifiedAt > 0
            && $verifiedAt <= now()->timestamp
            && $verifiedAt >= now()->subMinutes(10)->timestamp;
    }

    private function enforceOtpSendLimit(string $channel, string $destination, string $field): void
    {
        $normalized = mb_strtolower(trim($destination));
        $key = 'farast:otp:send:'.$channel.':'.hash('sha256', $normalized);

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $waitSeconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages([
                $field => 'برای امنیت حساب، پس از '.$waitSeconds.' ثانیه دوباره درخواست کد بدهید.',
            ]);
        }

        RateLimiter::hit($key, 600);
    }

    private function issueSmsOtp(string $phone, SmsService $sms): void
    {
        $this->enforceOtpSendLimit('sms', $phone, 'mobile');
        $code = (string) random_int(100000, 999999);
        OtpChallenge::where('mobile', $phone)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        OtpChallenge::create(['mobile' => $phone, 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(3)]);
        $sms->sendOtp($phone, $code);
    }

    private function consumeSmsOtp(string $phone, string $code): void
    {
        $result = DB::transaction(function () use ($phone, $code) {
            $otp = OtpChallenge::where('mobile', $phone)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->latest()
                ->lockForUpdate()
                ->first();

            if (! $otp) {
                return 'expired';
            }
            if ($otp->attempts >= 5) {
                return 'limit';
            }

            $otp->increment('attempts');
            if (! Hash::check($code, $otp->code_hash)) {
                return 'invalid';
            }

            $otp->update(['consumed_at' => now()]);

            return 'ok';
        });

        if ($result === 'limit') {
            abort(429, 'تعداد تلاش‌ها بیش از حد مجاز است.');
        }
        if ($result === 'invalid') {
            abort(422, 'کد نادرست است.');
        }
        abort_unless($result === 'ok', 422, 'کد منقضی شده است.');
    }
}
