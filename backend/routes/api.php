<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdvertisingController;
use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AskController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DataFeeder\CostController;
use App\Http\Controllers\Api\DataFeeder\FeeController;
use App\Http\Controllers\Api\DataFeeder\ImportController;
use App\Http\Controllers\Api\DataFeeder\ShopifyFinancialsController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\MoneyBackController;
use App\Http\Controllers\Api\ParentReportController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\TargetController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
| ZONALYTICS API. Paths match frontend/app/types/api.ts and are served under /api
| (NUXT_PUBLIC_API_BASE_URL=http://127.0.0.1:8001/api).
|
| Every route except login and password reset needs a valid Sanctum bearer token and an active
| account. Role permissions are checked per route ("permission:…"); client (tenant) access is
| checked by the form requests, which resolve ?client=… against the user's clients.
*/

// ── Auth (public) ──
// Per-IP cap on top of the per-email+IP limit inside the controller (stops email spraying)
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login-ip');
Route::middleware('throttle:password-reset')->group(function () {
    Route::post('auth/forgot-password', [PasswordResetController::class, 'forgot']);
    Route::post('auth/reset-password', [PasswordResetController::class, 'reset']);
});

Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function () {
    // ── Auth & bootstrap ──
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('meta', [MetaController::class, 'meta']);
    Route::get('products/options', [MetaController::class, 'productOptions']);
    Route::get('team/members', [MetaController::class, 'teamMembers']);

    // ── Analytics ──
    Route::get('overview', [AnalyticsController::class, 'overview'])->middleware('permission:overview.view');
    // Active parent list of the 10-day report (Overview › Period report)
    Route::get('report-parents', [ParentReportController::class, 'parents'])->middleware('permission:overview.view');
    Route::put('report-parents', [ParentReportController::class, 'saveParents'])->middleware('permission:feeder.products');
    Route::get('sales', [AnalyticsController::class, 'sales'])->middleware('permission:sales.view');
    Route::get('sales/asins', [AnalyticsController::class, 'salesAsins'])->middleware('permission:sales.view');
    Route::get('advertising', [AdvertisingController::class, 'index'])->middleware('permission:advertising.view');
    Route::get('advertising/{level}', [AdvertisingController::class, 'table'])
        ->whereIn('level', ['campaigns', 'ad-groups', 'targets', 'search-terms'])
        ->middleware('permission:advertising.view');
    Route::get('products', [ProductController::class, 'index'])->middleware('permission:products.view');
    // Manual catalog maintenance (until the SP-API catalog integration exists)
    Route::post('products', [ProductController::class, 'store'])->middleware('permission:feeder.products');
    Route::get('products/{asin}/catalog', [ProductController::class, 'catalog'])->where('asin', '[A-Za-z0-9]{10}')->middleware('permission:feeder.products');
    Route::patch('products/{asin}', [ProductController::class, 'update'])->where('asin', '[A-Za-z0-9]{10}')->middleware('permission:feeder.products');
    Route::get('products/{asin}', [ProductController::class, 'show'])
        ->where('asin', '[A-Za-z0-9]{10}')
        ->middleware('permission:products.view');
    Route::post('products/{asin}/notes', [ProductController::class, 'storeNote'])
        ->where('asin', '[A-Za-z0-9]{10}')
        ->middleware('permission:products.notes');
    Route::get('inventory', [AnalyticsController::class, 'inventory'])->middleware('permission:operations.view');
    Route::get('forecast', [AnalyticsController::class, 'forecast'])->middleware('permission:forecast.view');
    Route::get('profit', [AnalyticsController::class, 'profit'])->middleware('permission:profit.view');
    Route::get('launches', [AnalyticsController::class, 'launches'])->middleware('permission:launches.view');
    Route::get('launches/{asin}/curve', [AnalyticsController::class, 'launchCurve'])
        ->where('asin', '[A-Za-z0-9]{10}')
        ->middleware('permission:launches.view');

    // ── Alerts ──
    Route::get('alerts/rules', [AlertController::class, 'rules'])->middleware('permission:alerts.view');
    Route::put('alerts/rules/{id}', [AlertController::class, 'saveRule'])->middleware('permission:alerts.rules');
    Route::post('alerts/bulk', [AlertController::class, 'bulk'])->middleware('permission:alerts.manage');
    Route::get('alerts', [AlertController::class, 'index'])->middleware('permission:alerts.view');
    Route::patch('alerts/{id}', [AlertController::class, 'update'])->whereNumber('id')->middleware('permission:alerts.manage');

    // ── Reviews & Ask the Data ──
    Route::get('reviews/{type}', [ReviewController::class, 'show'])
        ->whereIn('type', ['weekly', 'monthly'])
        ->middleware('permission:reviews.view');
    // Edit vs approve is decided per change inside ReviewService
    Route::patch('reviews/{type}/{marketplace}', [ReviewController::class, 'update'])
        ->whereIn('type', ['weekly', 'monthly'])
        ->where('marketplace', '[A-Za-z]{2}')
        ->middleware('permission:reviews.edit|reviews.approve');
    // Anyone who can read the review may comment (client viewers included); staff resolve threads
    Route::post('reviews/{type}/{marketplace}/comments', [ReviewController::class, 'comment'])
        ->whereIn('type', ['weekly', 'monthly'])->where('marketplace', '[A-Za-z]{2}')
        ->middleware(['permission:reviews.view', 'throttle:ask']);
    Route::patch('reviews/{type}/{marketplace}/comments/{id}', [ReviewController::class, 'resolveComment'])
        ->whereIn('type', ['weekly', 'monthly'])->where('marketplace', '[A-Za-z]{2}')->whereNumber('id')
        ->middleware('permission:reviews.edit|reviews.approve');
    Route::post('reviews/{type}/versions/{id}/restore', [ReviewController::class, 'restore'])
        ->whereIn('type', ['weekly', 'monthly'])->whereNumber('id')
        ->middleware('permission:reviews.edit');
    Route::post('reviews/{type}/send', [ReviewController::class, 'send'])
        ->whereIn('type', ['weekly', 'monthly'])
        ->middleware(['permission:reviews.approve', 'throttle:ask']);
    Route::post('ask', [AskController::class, 'ask'])->middleware(['permission:ask.view', 'throttle:ask']);
    Route::get('ask/suggestions', [AskController::class, 'suggestions'])->middleware('permission:ask.view');

    // ── Team workspace ──
    Route::middleware('permission:workspace.view')->group(function () {
        Route::get('workspace', [WorkspaceController::class, 'index']);
        Route::patch('workspace/tasks/{id}', [WorkspaceController::class, 'updateTask'])->whereNumber('id');
        Route::put('workspace/notes/{marketplace}', [WorkspaceController::class, 'saveNote'])->where('marketplace', '[A-Za-z]{2}');
    });

    // ── Own account (every role) ──
    Route::get('account', [AccountController::class, 'show']);
    Route::put('account/email', [AccountController::class, 'email'])->middleware('throttle:password-reset');
    Route::put('account/password', [AccountController::class, 'password'])->middleware('throttle:password-reset');

    // ── Settings ──
    Route::put('settings/profile', [SettingsController::class, 'profile']);
    Route::put('settings/notifications', [SettingsController::class, 'notifications']);
    Route::get('settings', [SettingsController::class, 'index'])->middleware('permission:settings.view');
    Route::post('settings/users/invite', [SettingsController::class, 'invite'])->middleware('permission:settings.users');
    Route::patch('settings/users/{id}', [SettingsController::class, 'updateUser'])->whereNumber('id')->middleware('permission:settings.users');
    Route::delete('settings/users/{id}', [SettingsController::class, 'deleteUser'])->whereNumber('id')->middleware('permission:settings.users');
    Route::post('settings/users/{id}/send-reset', [SettingsController::class, 'sendReset'])->whereNumber('id')->middleware(['permission:settings.users', 'throttle:password-reset']);
    Route::post('settings/clients', [SettingsController::class, 'createClient'])->middleware('permission:settings.clients');
    Route::patch('settings/clients/{id}', [SettingsController::class, 'updateClient'])->where('id', '[a-z0-9-]+')->middleware('permission:settings.clients');
    Route::delete('settings/clients/{id}', [SettingsController::class, 'deleteClient'])->where('id', '[a-z0-9-]+')->middleware('permission:settings.clients');
    Route::post('settings/connections/{id}/reconnect', [SettingsController::class, 'reconnect'])->middleware('permission:settings.connections');
    Route::put('settings/goals', [SettingsController::class, 'goals'])->middleware('permission:settings.goals');

    // ── Target Planner (client-scoped: ?client=…) ──
    Route::prefix('targets')->group(function () {
        Route::middleware('permission:targets.view')->group(function () {
            Route::get('plans', [TargetController::class, 'index']);
            Route::get('plan', [TargetController::class, 'show']);
            Route::get('plans/{id}/history', [TargetController::class, 'history'])->whereNumber('id');
            Route::get('performance', [TargetController::class, 'performance']);
            Route::get('breakdown', [TargetController::class, 'breakdown']);
            Route::get('forecasts', [TargetController::class, 'forecasts']);
            // Team members write the BD team side, client viewers the client side
            Route::put('feedback', [TargetController::class, 'feedback']);
            Route::get('summary', [TargetController::class, 'summary']);
        });
        Route::middleware('permission:targets.manage')->group(function () {
            Route::post('plans', [TargetController::class, 'store']);
            Route::put('forecasts', [TargetController::class, 'updateForecasts']);
            Route::post('plans/copy', [TargetController::class, 'copy']);
            Route::put('plans/{id}', [TargetController::class, 'update'])->whereNumber('id');
            Route::post('plans/{id}/notes', [TargetController::class, 'storeNote'])->whereNumber('id');
        });
    });

    // ── Money Back (Sellerboard Returns / Lost & Damaged reports, case tracking) ──
    Route::prefix('money-back')->group(function () {
        Route::middleware('permission:profit.view')->group(function () {
            Route::get('{type}/summary', [MoneyBackController::class, 'summary'])->whereIn('type', ['returns', 'lost-damaged']);
            Route::get('{type}/items', [MoneyBackController::class, 'items'])->whereIn('type', ['returns', 'lost-damaged']);
            Route::get('{type}/imports', [MoneyBackController::class, 'imports'])->whereIn('type', ['returns', 'lost-damaged']);
        });
        Route::middleware('permission:feeder.import')->group(function () {
            Route::post('{type}/imports', [MoneyBackController::class, 'import'])->whereIn('type', ['returns', 'lost-damaged'])->middleware('throttle:imports');
            Route::post('items/bulk', [MoneyBackController::class, 'bulk']);
            Route::patch('items/{id}', [MoneyBackController::class, 'update'])->whereNumber('id');
        });
    });

    // ── Data Feeder (every route except meta is client-scoped: ?client=…) ──
    Route::prefix('data-feeder')->group(function () {
        Route::get('meta', [ImportController::class, 'meta'])->middleware('permission:feeder.view');

        Route::middleware('permission:feeder.view')->group(function () {
            Route::get('imports', [ImportController::class, 'index']);
            Route::get('imports/{id}', [ImportController::class, 'show'])->whereNumber('id');
            Route::get('imports/{id}/rows', [ImportController::class, 'rows'])->whereNumber('id');
            Route::get('imports/{id}/errors.csv', [ImportController::class, 'errors'])->whereNumber('id');
            Route::get('imports/{id}/file', [ImportController::class, 'file'])->whereNumber('id');
            Route::get('cogs', [CostController::class, 'index']);
            Route::get('cogs/{asin}', [CostController::class, 'show'])->where('asin', '[A-Za-z0-9]{10}');
            Route::get('fees', [FeeController::class, 'index']);
            Route::get('fees/{entryId}', [FeeController::class, 'show'])->whereNumber('entryId');
            Route::get('shopify-financials', [ShopifyFinancialsController::class, 'index']);
            Route::get('shopify-financials/template', [ShopifyFinancialsController::class, 'template']);
            Route::get('sellerboard-parents', [ParentReportController::class, 'imports']);
        });
        Route::middleware(['permission:feeder.import', 'throttle:imports'])->group(function () {
            Route::post('sellerboard-parents', [ParentReportController::class, 'import']);
            Route::post('imports', [ImportController::class, 'store']);
            Route::post('imports/{id}/preview', [ImportController::class, 'preview'])->whereNumber('id');
            Route::post('imports/{id}/retry', [ImportController::class, 'retry'])->whereNumber('id');
        });
        Route::post('imports/{id}/confirm', [ImportController::class, 'confirm'])->whereNumber('id')->middleware('permission:feeder.confirm');
        Route::post('cogs', [CostController::class, 'store'])->middleware('permission:feeder.cogs');
        Route::middleware('permission:feeder.fees')->group(function () {
            Route::post('fees', [FeeController::class, 'store']);
            Route::put('fees/{entryId}', [FeeController::class, 'update'])->whereNumber('entryId');
            Route::post('fees/{entryId}/void', [FeeController::class, 'void'])->whereNumber('entryId');
            Route::put('shopify-financials', [ShopifyFinancialsController::class, 'save']);
            Route::delete('shopify-financials/{id}', [ShopifyFinancialsController::class, 'destroy'])->whereNumber('id');
        });
    });
});
