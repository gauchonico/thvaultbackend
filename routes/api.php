<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ShowController;
use App\Http\Controllers\Api\WatchHistoryController;
use App\Http\Controllers\Api\WatchlistController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\HeroSlideController;
use App\Http\Controllers\Api\GenreController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\PromoCardController;
use App\Http\Controllers\Api\V1\ResearcherHomeController;
use App\Http\Controllers\Api\V1\ResearcherSearchController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\AdController;
use App\Http\Controllers\Api\ReleaseNoteController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\AdminSubscriptionController;
use App\Http\Controllers\Api\VideoMetaController;
use App\Http\Controllers\Api\PreviewController;
use App\Http\Controllers\Api\AdminPlanController;
use App\Http\Controllers\Api\PlaybackController;
use App\Http\Controllers\Api\EpaperController;
use App\Http\Controllers\Api\AdminEpaperController;
use App\Http\Controllers\Api\PlayController;
use App\Http\Controllers\Api\PartnerController;
use App\Http\Controllers\Api\AdminPartnerController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\AdminReferralController;
use App\Http\Controllers\Api\AppReleaseController;
use App\Http\Controllers\Api\DeviceLoginController;

// ─── Public routes ────────────────────────────────────────────────────────────
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login',    [AuthController::class, 'login']);

// Shows are public (browsable without login)
Route::get('/shows',     [ShowController::class, 'index']);
Route::get('/shows/{show}', [ShowController::class, 'show']);
Route::get('/hero-slides', [HeroSlideController::class, 'index']);
Route::get('/genres', [GenreController::class, 'index']);
Route::get('/tags',   [TagController::class,   'index']);
Route::get('/channels', [ChannelController::class, 'index']);
Route::get('/promo-cards', [PromoCardController::class, 'index']);
Route::get('/plans', [PlanController::class, 'index']);
Route::get('/ads/active', [AdController::class, 'active']);
Route::get('/release-notes/latest', [ReleaseNoteController::class, 'latest']);

// App downloads: the newest published build (the TV app also uses it to offer updates).
Route::get('/app-releases/latest', [AppReleaseController::class, 'latest']);

// TV sign-in with a phone: the TV gets a code and polls; a signed-in phone approves it.
Route::post('/device-login',      [DeviceLoginController::class, 'start'])->middleware('throttle:10,1');
Route::post('/device-login/poll', [DeviceLoginController::class, 'poll'])->middleware('throttle:60,1');

// ePaper: the newsstand and edition details are public; the PDF itself needs an account.
Route::get('/epaper/newsstand',                          [EpaperController::class, 'newsstand']);
Route::get('/epaper/publications/{publication:slug}',    [EpaperController::class, 'publication']);
Route::get('/epaper/editions/{edition}',                 [EpaperController::class, 'edition']);

// Clubs and creators: hubs are public; following needs an account.
Route::get('/partners',                   [PartnerController::class, 'index']);
Route::get('/partners/{partner:slug}',    [PartnerController::class, 'show']);

// Playback heartbeats for view counts and watch time. Public, so signed-out viewers count.
Route::post('/plays', [PlayController::class, 'heartbeat'])->middleware('throttle:120,1');

// Invite links: who invited you and the welcome offer.
Route::get('/referrals/{code}', [ReferralController::class, 'lookup'])->middleware('throttle:30,1')->where('code', '[A-Za-z0-9]{3,16}');

// Payments: public config + the provider's webhook (it can't send our auth token).
Route::get('/payments/config', [PaymentController::class, 'config']);
Route::match(['get', 'post'], '/payments/notify/{provider}', [PaymentController::class, 'notify']);

// ─── Authenticated routes ─────────────────────────────────────────────────────
Route::middleware('auth:sanctum')->group(function () {

    // Auth
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me',      [AuthController::class, 'me']);
    Route::put('/me',          [AuthController::class, 'updateProfile']);
    Route::put('/me/password', [AuthController::class, 'updatePassword']);

    // Refer & earn
    Route::get('/me/referrals', [ReferralController::class, 'me']);

    // Approving a TV sign-in from a phone or computer
    Route::middleware('throttle:20,1')->group(function () {
        Route::get('/device-login/{code}',          [DeviceLoginController::class, 'show']);
        Route::post('/device-login/{code}/approve', [DeviceLoginController::class, 'approve']);
        Route::post('/device-login/{code}/deny',    [DeviceLoginController::class, 'deny']);
    });

    // Following clubs and creators
    Route::get('/me/following',                       [PartnerController::class, 'following']);
    Route::post('/partners/{partner:slug}/follow',    [PartnerController::class, 'follow']);
    Route::delete('/partners/{partner:slug}/follow',  [PartnerController::class, 'unfollow']);

    // Watch history (continue watching)
    Route::get('/watch-history',            [WatchHistoryController::class, 'index']);
    Route::post('/watch-history',           [WatchHistoryController::class, 'store']);
    Route::delete('/watch-history/{showId}',[WatchHistoryController::class, 'destroy']);

    // Watchlist (watch later)
    Route::get('/watchlist',                    [WatchlistController::class, 'index']);
    Route::post('/watchlist',                   [WatchlistController::class, 'store']);
    Route::delete('/watchlist/{showId}',        [WatchlistController::class, 'destroy']);
    Route::get('/watchlist/check/{showId}',     [WatchlistController::class, 'check']);

    // Subscriptions (payment-free for now — a plan pick just activates immediately)
    Route::get('/subscriptions/current', [SubscriptionController::class, 'current']);
    Route::post('/subscriptions',        [SubscriptionController::class, 'store']);

    // Freemium preview allowance on Subscribers content
    Route::post('/preview/heartbeat', [PreviewController::class, 'heartbeat']);

    // DRM-protected (VdoCipher) episodes: a fresh one-time playback token per play
    Route::post('/episodes/{episode}/playback', [PlaybackController::class, 'store'])->middleware('throttle:30,1');

    // ePaper PDF, streamed after the same Free/Subscribers check as shows
    Route::get('/epaper/editions/{edition}/file', [EpaperController::class, 'file'])->middleware('throttle:60,1');
    Route::get('/epaper/editions/{edition}/search', [EpaperController::class, 'search'])->middleware('throttle:60,1');

    // Mobile money payments (only live when PAYMENTS_DRIVER isn't 'none')
    Route::post('/payments',             [PaymentController::class, 'store']);
    Route::get('/payments/{reference}',  [PaymentController::class, 'show']);

    // Researcher Portal — gated behind auth since each search costs an OpenAI call.
    Route::prefix('v1/researcher')->group(function () {
        Route::post('/search', [ResearcherSearchController::class, 'search']);
        Route::get('/outlets', [ResearcherSearchController::class, 'outlets']);
        Route::get('/prefs',    [ResearcherHomeController::class, 'prefs']);
        Route::put('/prefs',    [ResearcherHomeController::class, 'updatePrefs']);
        Route::get('/digest',   [ResearcherHomeController::class, 'digest'])->middleware('throttle:60,1');
        Route::get('/editions', [ResearcherHomeController::class, 'editions']);
    });
});

// ─── Staff console ───────────────────────────────────────────────────────────
// Each group lists the staff roles that may use it; admins can use everything.

// Editors (and admins): shows, podcasts, ePaper, channels, home page, ads and app downloads
Route::middleware(['auth:sanctum', 'staff:editor'])->prefix('admin')->group(function () {
    Route::get('/video-meta',                     [VideoMetaController::class, 'show']);
    Route::post('/episodes/{showId}',             [AdminController::class, 'addEpisode']);
    Route::put('/episodes/{episode}',             [AdminController::class, 'updateEpisode']);
    Route::delete('/episodes/{episode}',          [AdminController::class, 'deleteEpisode']);
    Route::get('/hero-slides',                    [HeroSlideController::class, 'adminIndex']);
    Route::post('/hero-slides',                   [HeroSlideController::class, 'store']);
    Route::delete('/hero-slides/{heroSlide}',     [HeroSlideController::class, 'destroy']);
    Route::put('/hero-slides/reorder',            [HeroSlideController::class, 'reorder']);
    Route::put('/hero-slides/{heroSlide}',        [HeroSlideController::class, 'update']);
    Route::post('/shows',           [ShowController::class, 'store']);
    Route::put('/shows/{show}',     [ShowController::class, 'update']);
    Route::delete('/shows/{show}',  [ShowController::class, 'destroy']);
    Route::get('/genres',  [GenreController::class, 'index']);
    Route::post('/genres', [GenreController::class, 'store']);
    Route::delete('/genres/{genre}', [GenreController::class, 'destroy']);
    Route::post('/genres/{genre}/attach', [GenreController::class, 'attachShow']);
    Route::post('/genres/{genre}/detach', [GenreController::class, 'detachShow']);
    Route::get('/tags',  [TagController::class, 'index']);
    Route::post('/tags', [TagController::class, 'store']);
    Route::delete('/tags/{tag}', [TagController::class, 'destroy']);
    Route::post('/tags/{tag}/attach', [TagController::class, 'attachShow']);
    Route::post('/tags/{tag}/detach', [TagController::class, 'detachShow']);
    Route::get('/channels',            [ChannelController::class, 'index']);
    Route::post('/channels',           [ChannelController::class, 'store']);
    Route::put('/channels/{channel}',  [ChannelController::class, 'update']);
    Route::delete('/channels/{channel}', [ChannelController::class, 'destroy']);
    Route::get('/promo-cards',               [PromoCardController::class, 'index']);
    Route::post('/promo-cards',              [PromoCardController::class, 'store']);
    Route::put('/promo-cards/{promoCard}',   [PromoCardController::class, 'update']);
    Route::delete('/promo-cards/{promoCard}', [PromoCardController::class, 'destroy']);
    Route::get('/ads',            [AdController::class, 'index']);
    Route::post('/ads',           [AdController::class, 'store']);
    Route::put('/ads/{ad}',       [AdController::class, 'update']);
    Route::delete('/ads/{ad}',    [AdController::class, 'destroy']);
    Route::get('/release-notes',                    [ReleaseNoteController::class, 'index']);
    Route::post('/release-notes',                   [ReleaseNoteController::class, 'store']);
    Route::put('/release-notes/{releaseNote}',      [ReleaseNoteController::class, 'update']);
    Route::delete('/release-notes/{releaseNote}',   [ReleaseNoteController::class, 'destroy']);
    Route::get('/epaper/publications',                   [AdminEpaperController::class, 'publications']);
    Route::post('/epaper/publications',                  [AdminEpaperController::class, 'storePublication']);
    Route::put('/epaper/publications/{publication}',     [AdminEpaperController::class, 'updatePublication']);
    Route::delete('/epaper/publications/{publication}',  [AdminEpaperController::class, 'destroyPublication']);
    Route::get('/epaper/editions',                       [AdminEpaperController::class, 'editions']);
    Route::post('/epaper/editions',                      [AdminEpaperController::class, 'storeEdition']);
    Route::put('/epaper/editions/{edition}',             [AdminEpaperController::class, 'updateEdition']);
    Route::delete('/epaper/editions/{edition}',          [AdminEpaperController::class, 'destroyEdition']);
    Route::post('/epaper/editions/{edition}/read-text',  [AdminEpaperController::class, 'readText']);
    Route::post('/epaper/uploads',                       [AdminEpaperController::class, 'startUpload']);
    Route::post('/epaper/uploads/{uploadId}/chunks',     [AdminEpaperController::class, 'uploadChunk']);
    Route::delete('/epaper/uploads/{uploadId}',          [AdminEpaperController::class, 'cancelUpload']);
    Route::get('/app-releases',                          [AppReleaseController::class, 'index']);
    Route::post('/app-releases',                         [AppReleaseController::class, 'store']);
    Route::put('/app-releases/{appRelease}',             [AppReleaseController::class, 'update']);
    Route::delete('/app-releases/{appRelease}',          [AppReleaseController::class, 'destroy']);
    Route::post('/app-releases/uploads',                 [AppReleaseController::class, 'startUpload']);
    Route::post('/app-releases/uploads/{uploadId}/chunks', [AppReleaseController::class, 'uploadChunk']);
    Route::delete('/app-releases/uploads/{uploadId}',    [AppReleaseController::class, 'cancelUpload']);
});

// Editors and Analyst / Finance: content analytics, and the partner list for show forms
Route::middleware(['auth:sanctum', 'staff:editor,finance'])->prefix('admin')->group(function () {
    Route::get('/analytics',      [AnalyticsController::class, 'index']);
    Route::get('/partners',               [AdminPartnerController::class, 'index']);
});

// Analyst / Finance (and admins): plans, subscribers, payments, referrals, partners and revenue share
Route::middleware(['auth:sanctum', 'staff:finance'])->prefix('admin')->group(function () {
    Route::get('/plans',                      [AdminPlanController::class, 'index']);
    Route::post('/plans',                     [AdminPlanController::class, 'store']);
    Route::put('/plans/reorder',              [AdminPlanController::class, 'reorder']);
    Route::put('/plans/{plan}',               [AdminPlanController::class, 'update']);
    Route::get('/settings/freemium',          [AdminPlanController::class, 'freemium']);
    Route::put('/settings/freemium',          [AdminPlanController::class, 'updateFreemium']);
    Route::get('/subscriptions/summary',              [AdminSubscriptionController::class, 'summary']);
    Route::get('/subscriptions',                      [AdminSubscriptionController::class, 'index']);
    Route::post('/subscriptions/grant',               [AdminSubscriptionController::class, 'grant']);
    Route::post('/subscriptions/{subscription}/extend', [AdminSubscriptionController::class, 'extend']);
    Route::put('/subscriptions/{subscription}',       [AdminSubscriptionController::class, 'update']);
    Route::get('/payments',                           [AdminSubscriptionController::class, 'payments']);
    Route::get('/sales',                              [AdminSubscriptionController::class, 'sales']);
    Route::post('/payments/{payment}/refresh',        [AdminSubscriptionController::class, 'refreshPayment']);
    Route::get('/revenue-share',  [AnalyticsController::class, 'revenueShare']);
    Route::get('/referrals',           [AdminReferralController::class, 'index']);
    Route::put('/settings/referrals',  [AdminReferralController::class, 'updateSettings']);
    Route::post('/partners',              [AdminPartnerController::class, 'store']);
    Route::put('/partners/{partner}',     [AdminPartnerController::class, 'update']);
    Route::delete('/partners/{partner}',  [AdminPartnerController::class, 'destroy']);
});

// Admins only: user accounts and staff roles
Route::middleware(['auth:sanctum', 'staff'])->prefix('admin')->group(function () {
    Route::get('/users',                          [AdminController::class, 'users']);
    Route::put('/users/{user}/role',             [AdminController::class, 'updateRole']);
});
