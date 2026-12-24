<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ContentDiscussionController;
use App\Http\Controllers\GlobalAssistantController;
use App\Http\Controllers\AdminPlatformController;
use App\Http\Controllers\CanvaController;
use App\Http\Controllers\ProviderAdminController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EditorAiAssistController;
use App\Http\Controllers\EditorController;
use App\Http\Controllers\EditorSaveController;
use App\Http\Controllers\EditorDocumentStateController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SocialController;
use App\Http\Controllers\StoreCartController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\StoreLibraryController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\TypingPreflightController;
use App\Http\Controllers\UserFileController;
use App\Http\Controllers\VoiceController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\PlatformCompletionController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

Route::get('/', function () {
    $recentProjects = auth()->check() && Schema::hasTable('farast_projects')
        ? auth()->user()->projects()->latest()->limit(3)->get()
        : collect();

    $homeProducts = Schema::hasTable('store_products')
        ? \App\Models\StoreProduct::query()
            ->with(['images', 'category'])
            ->published()
            ->orderByDesc('featured')
            ->orderBy('sort_order')
            ->latest('published_at')
            ->limit(4)
            ->get()
        : collect();

    $homeCategories = Schema::hasTable('store_categories') && Schema::hasTable('store_products')
        ? \App\Models\StoreCategory::query()
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->whereHas('products', fn ($query) => $query->published())
            ->withCount(['products as published_products_count' => fn ($query) => $query->published()])
            ->orderBy('sort_order')
            ->limit(6)
            ->get()
        : collect();

    return view('home', compact('recentProjects', 'homeProducts', 'homeCategories'));
})->name('home');
Route::get('/storage/managed/{file}', [\App\Http\Controllers\ManagedStoragePublicController::class, 'show'])->whereNumber('file')->name('storage.managed.public');
Route::get('/search', [SearchController::class, 'index'])->name('search');
Route::get('/search/suggestions', [SearchController::class, 'suggestions'])->middleware('throttle:60,1')->name('search.suggestions');
Route::get('/blog', [BlogController::class, 'index'])->name('blog');
Route::get('/community', [ContentDiscussionController::class, 'communityIndex'])->name('community.index');
Route::middleware('auth')->group(function () {
    Route::get('/my/community', [ContentDiscussionController::class, 'myDiscussions'])->name('community.mine');
    Route::put('/my/community/{discussion}', [ContentDiscussionController::class, 'updateOwn'])->middleware('throttle:10,10')->name('community.mine.update');
    Route::delete('/my/community/{discussion}', [ContentDiscussionController::class, 'withdrawOwn'])->middleware('throttle:10,10')->name('community.mine.withdraw');
});
Route::get('/community/members/{user}', [ContentDiscussionController::class, 'member'])->whereNumber('user')->name('community.member');
Route::post('/discussions', [ContentDiscussionController::class, 'store'])->middleware(['auth', 'throttle:5,10'])->name('discussions.store');
Route::post('/discussions/{discussion}/reaction', [ContentDiscussionController::class, 'react'])->middleware(['auth', 'throttle:30,10'])->name('discussions.reaction');
Route::post('/discussions/{discussion}/report', [ContentDiscussionController::class, 'report'])->middleware(['auth', 'throttle:5,10'])->name('discussions.report');
Route::post('/discussions/{discussion}/follow', [ContentDiscussionController::class, 'toggleFollow'])->middleware(['auth', 'throttle:30,10'])->name('discussions.follow');
Route::post('/discussions/{discussion}/reply', [ContentDiscussionController::class, 'publicReply'])->middleware(['auth', 'throttle:5,10'])->name('discussions.public-reply');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('blog.show');
Route::get('/store',[StoreController::class,'index'])->name('store');
Route::get('/store/category/{slug}',[StoreController::class,'category'])->name('store.category');
Route::get('/store/product/{slug}',[StoreController::class,'product'])->name('store.product');
Route::post('/store/smart-offers/{assignment}/interaction', [StoreController::class, 'trackSmartOfferInteraction'])->middleware(['auth', 'throttle:30,10'])->name('store.smart-offer.interaction');
Route::get('/store/preview/{preview}',[StoreController::class,'preview'])->middleware(['throttle:120,10'])->name('store.preview');
Route::get('/cart',[StoreCartController::class,'index'])->name('cart');
Route::get('/cart/summary',[StoreCartController::class,'summary'])->middleware('throttle:60,1')->name('cart.summary');
Route::post('/cart/products/{product}',[StoreCartController::class,'add'])->middleware('throttle:60,10')->name('cart.add');
Route::post('/cart/products/{product}/update',[StoreCartController::class,'update'])->middleware('throttle:60,10')->name('cart.update');
Route::post('/cart/products/{product}/remove',[StoreCartController::class,'remove'])->middleware('throttle:60,10')->name('cart.remove');
Route::post('/cart/checkout',[StoreCartController::class,'checkout'])->middleware(['auth','throttle:10,10'])->name('cart.checkout');
Route::post('/cart/coupon',[StoreCartController::class,'applyCoupon'])->middleware('throttle:30,10')->name('cart.coupon');
Route::post('/cart/coupon/clear',[StoreCartController::class,'clearCoupon'])->middleware('throttle:30,10')->name('cart.coupon.clear');
Route::get('/pricing',[EditorController::class,'pricing'])->name('pricing');
Route::post('/assistant/chat/stream',[GlobalAssistantController::class,'chatStream'])->middleware(['auth','throttle:20,1'])->name('assistant.chat.stream');
Route::post('/assistant/chat',[GlobalAssistantController::class,'chat'])->middleware(['auth','throttle:20,1'])->name('assistant.chat');
Route::get('/assistant/history',[GlobalAssistantController::class,'history'])->middleware(['auth','throttle:30,1'])->name('assistant.history');
Route::get('/assistant/memories',[GlobalAssistantController::class,'memories'])->middleware(['auth','throttle:30,1'])->name('assistant.memories');
Route::post('/assistant/memories',[GlobalAssistantController::class,'saveMemory'])->middleware(['auth','throttle:10,1'])->name('assistant.memories.store');
Route::delete('/assistant/memories',[GlobalAssistantController::class,'clearMemories'])->middleware(['auth','throttle:5,1'])->name('assistant.memories.clear');
Route::delete('/assistant/history',[GlobalAssistantController::class,'clearHistory'])->middleware(['auth','throttle:5,1'])->name('assistant.history.clear');
Route::get('/assistant/voice/status',[GlobalAssistantController::class,'voiceStatus'])->middleware(['auth','throttle:60,1'])->name('assistant.voice.status');
Route::get('/assistant/csrf-token',function(){return response()->json(['token'=>csrf_token()],200,['Cache-Control'=>'no-store']);})->middleware(['auth','throttle:60,1'])->name('assistant.csrf-token');
Route::post('/assistant/voice/stream-token',[VoiceController::class,'streamToken'])->middleware(['auth','throttle:30,1','capability:can_voice'])->name('assistant.voice.stream-token');
Route::post('/assistant/transcribe',[GlobalAssistantController::class,'transcribe'])->middleware(['auth','throttle:20,1'])->name('assistant.transcribe');
Route::post('/assistant/speak',[GlobalAssistantController::class,'speak'])->middleware(['auth','throttle:30,1'])->name('assistant.speak');
Route::get('/social',[SocialController::class,'index'])->name('social');
Route::view('/terms','legal.terms')->name('terms');
Route::view('/refund-policy','legal.refunds')->name('refunds');
Route::view('/privacy','legal.privacy')->name('privacy');

Route::get('/trust', function () {
    $rawBadges = Schema::hasTable('site_settings') ? \App\Models\SiteSetting::read('trust_badges', '[]') : '[]';
    $decodedBadges = json_decode((string) $rawBadges, true);
    $trustBadges = is_array($decodedBadges) ? collect($decodedBadges)->filter(function ($badge) {
        if (!is_array($badge) || empty($badge['name'])) return false;
        $image = (string) ($badge['image'] ?? '');
        $verifyUrl = (string) ($badge['verify_url'] ?? '');
        $validImage = str_starts_with($image, '/storage/') || (filter_var($image, FILTER_VALIDATE_URL) && parse_url($image, PHP_URL_SCHEME) === 'https');
        $validVerifyUrl = $verifyUrl === '' || (filter_var($verifyUrl, FILTER_VALIDATE_URL) && parse_url($verifyUrl, PHP_URL_SCHEME) === 'https');
        return $validImage && $validVerifyUrl;
    })->values() : collect();

    return view('legal.trust', compact('trustBadges'));
})->name('trust');


// Guest / public support chat widget endpoint
Route::post('/api/support/guest-message', [SupportController::class, 'guestMessage'])
    ->middleware('throttle:20,10')
    ->name('support.guest');

Route::get('/assets/sounds/{file}',function(string $file){abort_unless(preg_match('/^[0-9]{2}-[a-z0-9-]+\.ogg$/',$file)===1);$path=base_path('FARAST-UI-SOUNDS/OGG/'.$file);abort_unless(is_file($path),404);return response()->file($path,['Content-Type'=>'audio/ogg','Cache-Control'=>'public, max-age=31536000, immutable','X-Content-Type-Options'=>'nosniff']);})->where('file','[0-9]{2}-[A-Za-z0-9-]+\.ogg')->name('assets.sounds');

Route::get('/login',[AuthController::class,'showLogin'])->name('login');
Route::post('/login/phone',[AuthController::class,'phoneContinue'])->middleware('throttle:10,10')->name('login.phone');
Route::get('/login/password',[AuthController::class,'passwordForm'])->name('login.password');
Route::post('/login/password',[AuthController::class,'passwordLogin'])->middleware('throttle:10,10')->name('login.password.store');
Route::get('/register',[AuthController::class,'registerForm'])->name('register');
Route::post('/register',[AuthController::class,'registerStore'])->middleware('throttle:10,10')->name('register.store');
Route::post('/login/register/verify',[AuthController::class,'verifyRegistrationOtp'])->middleware('throttle:10,10')->name('register.otp.verify');
Route::post('/login/request-otp',[AuthController::class,'requestOtp'])->middleware('throttle:5,10')->name('login.otp');
Route::get('/login/email',[AuthController::class,'emailLoginForm'])->name('login.email');
Route::post('/login/email',[AuthController::class,'requestEmailOtp'])->middleware('throttle:5,10')->name('login.email.request');
Route::post('/login/email/verify',[AuthController::class,'verifyEmailOtp'])->middleware('throttle:10,10')->name('login.email.verify');
Route::get('/forgot-password',[AuthController::class,'forgotPasswordForm'])->name('password.request');
Route::post('/forgot-password',[AuthController::class,'sendPasswordResetOtp'])->middleware('throttle:5,10')->name('password.email');
Route::post('/forgot-password/verify',[AuthController::class,'verifyPasswordResetOtp'])->middleware('throttle:10,10')->name('password.verify');
Route::get('/reset-password',[AuthController::class,'resetPasswordForm'])->name('password.reset');
Route::post('/reset-password',[AuthController::class,'resetPassword'])->middleware('throttle:10,10')->name('password.update');
Route::get('/login/email/mobile',[AuthController::class,'emailMobileForm'])->name('login.email.mobile');
Route::post('/login/email/mobile',[AuthController::class,'requestEmailMobileOtp'])->middleware('throttle:5,10')->name('login.email.mobile.request');
Route::post('/login/email/mobile/verify',[AuthController::class,'verifyEmailMobileOtp'])->middleware('throttle:10,10')->name('login.email.mobile.verify');
Route::get('/readiness', \App\Http\Controllers\ReadinessController::class)->name('readiness');
Route::post('/logout',[AuthController::class,'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/two-factor/challenge', [\App\Http\Controllers\AccountTwoFactorController::class, 'challenge'])
        ->middleware('throttle:30,1')->name('two-factor.challenge');
    Route::post('/two-factor/challenge', [\App\Http\Controllers\AccountTwoFactorController::class, 'verifyChallenge'])
        ->middleware('throttle:10,1')->name('two-factor.challenge.verify');
});

Route::get('/editor/voice/status',[VoiceController::class,'voiceStatus'])->middleware(['throttle:60,1','web'])->name('editor.voice.status');
Route::get('/editor/voice/health',function(){
    $gateway=rtrim(trim((string)config('services.ai_gateway.url','')),'/');
    if($gateway==='')return response()->json(['status'=>'unavailable'],503,['Cache-Control'=>'no-store']);
    try{
        $upstream=\Illuminate\Support\Facades\Http::acceptJson()->connectTimeout(8)->timeout(55)->get($gateway.'/health');
        $data=$upstream->json();
        $ready=$upstream->successful()&&is_array($data)&&($data['status']??null)==='ok'
            &&($data['asr_configured']??false)===true&&($data['tts_configured']??false)===true&&($data['chat_configured']??false)===true;
        return response()->json([
            'status'=>$ready?'ok':'unavailable',
            'asr_configured'=>(bool)($data['asr_configured']??false),
            'tts_configured'=>(bool)($data['tts_configured']??false),
            'chat_configured'=>(bool)($data['chat_configured']??false),
        ],$ready?200:503,['Cache-Control'=>'no-store']);
    }catch(\Throwable $e){
        \Illuminate\Support\Facades\Log::warning('Voice gateway health proxy failed',['exception'=>get_class($e)]);
        return response()->json(['status'=>'unavailable'],503,['Cache-Control'=>'no-store']);
    }
})->middleware(['auth','throttle:60,1','web'])->name('editor.voice.health');
Route::post('/editor/voice/stream-config',[VoiceController::class,'streamConfig'])->middleware('throttle:120,1')->name('editor.voice.stream-config');
Route::post('/editor/voice/provider-config',[VoiceController::class,'streamProviderConfig'])->middleware('throttle:120,1')->name('editor.voice.provider-config');
Route::post('/editor/voice/stream-usage',[VoiceController::class,'streamUsage'])->middleware('throttle:120,1')->name('editor.voice.stream-usage');
Route::post('/editor/upload',[EditorController::class,'upload'])->middleware('throttle:20,10')->name('editor.upload');

Route::middleware('auth')->group(function(){
    Route::get('/announcements',[AnnouncementController::class,'index'])->name('announcements');
    Route::get('/editor/preflight/estimate',[TypingPreflightController::class,'estimate'])->middleware('throttle:30,10')->name('editor.preflight.estimate.get');
    Route::post('/editor/preflight/estimate',[TypingPreflightController::class,'estimate'])->middleware('throttle:30,10')->name('editor.preflight.estimate');
    Route::post('/editor/preflight/accept',[TypingPreflightController::class,'accept'])->middleware('throttle:30,10')->name('editor.preflight.accept');
    Route::post('/editor/preflight/decline',[TypingPreflightController::class,'decline'])->middleware('throttle:30,10')->name('editor.preflight.decline');
    Route::get('/editor/pending',[EditorController::class,'pending'])->middleware('throttle:60,10')->name('editor.pending');
    Route::get('/library',[StoreLibraryController::class,'index'])->name('library');
    Route::post('/library/{libraryItem}/download',[StoreLibraryController::class,'issue'])->middleware('throttle:20,10')->name('library.download.issue');
    Route::get('/downloads/{download}',[StoreLibraryController::class,'stream'])->middleware('throttle:60,10')->name('store.download.stream');
    Route::get('/editor/files',[UserFileController::class,'index'])->middleware('throttle:60,10')->name('editor.files.index');
    Route::post('/editor/files',[UserFileController::class,'upload'])->middleware('throttle:20,10')->name('editor.files.upload');
    Route::post('/editor/files/{file}/select',[UserFileController::class,'select'])->middleware('throttle:30,10')->name('editor.files.select');
    Route::delete('/editor/files/{file}',[UserFileController::class,'destroy'])->middleware('throttle:30,10')->name('editor.files.destroy');
});


// Explicit, user-controlled first-party marketing preferences.
Route::middleware('auth')->group(function () {
    Route::get('/account/marketing-preferences', [\App\Http\Controllers\MarketingPreferenceController::class, 'edit'])->name('account.marketing-preferences.edit');
    Route::put('/account/marketing-preferences', [\App\Http\Controllers\MarketingPreferenceController::class, 'update'])->middleware('throttle:10,10')->name('account.marketing-preferences.update');
});
