<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\ApiController;
use App\Http\Controllers\Admin\AppSettingController;
use App\Http\Controllers\Admin\ArticleController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\BatchController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PostController as AdminPostController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\SecurityController;
use App\Http\Controllers\Admin\SessionController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\StoreController as AdminStoreController;
use App\Http\Controllers\Admin\StoreSiteController;
use App\Http\Controllers\Admin\StoreReportController;
use App\Http\Controllers\Admin\TestDataController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ErrorReportController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\StoreWebController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- app của khách (docs/API.md)
Route::middleware('api.rule')->group(function () {
    Route::get('app/latest', [LibraryController::class, 'latestApp']);
    Route::post('pay/sepay', [PaymentWebhookController::class, 'sepay']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
});
Route::middleware('app.version')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('api.rule');
    Route::middleware(['token:app', 'api.rule'])->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::get('products', [LibraryController::class, 'index']);
        Route::get('products/{id}/media', [LibraryController::class, 'media']);
        Route::get('products/{id}/media/{key}/file', [LibraryController::class, 'file']);
        Route::post('app/errors', ErrorReportController::class);
        Route::post('shops', [ShopController::class, 'store']);
        Route::get('posts', [PostController::class, 'index']);
        Route::post('posts', [PostController::class, 'store']);
    });
});

// ---------------------------------------------------------------- bán lẻ trên Zalo Mini App (docs/ZALO_MINI_APP.md) và website
Route::prefix('store')->middleware('api.rule')->group(function () {
    Route::get('/', [StoreController::class, 'show']);
    Route::get('products', [StoreController::class, 'products']);
    Route::get('products/{id}', [StoreController::class, 'product']);
    Route::get('products/{id}/reviews', [StoreController::class, 'reviews']);
    Route::get('banners', [StoreController::class, 'banners']);
    Route::get('categories', [StoreController::class, 'categories']);
    Route::get('best-sellers', [StoreController::class, 'bestSellers']);
    Route::get('articles', [StoreController::class, 'articles']);
    Route::get('articles/{id}', [StoreController::class, 'article'])->where('id', '[0-9]{1,18}');
    Route::post('login', [StoreController::class, 'login']);
    Route::get('points', [StoreController::class, 'points']);
    Route::get('coupons', [StoreController::class, 'coupons']);
    Route::get('coupons/{code}', [StoreController::class, 'coupon']);
    Route::get('referral', [StoreController::class, 'referral']);
    Route::get('wheel', [StoreController::class, 'wheel']);
    Route::get('offers', [StoreController::class, 'offers']);
    Route::post('offers', [StoreController::class, 'chooseOffers']);
    Route::post('orders/{code}/spin', [StoreController::class, 'spin']);
    Route::get('reviews', [StoreController::class, 'myReviews']);
    Route::post('reviews', [StoreController::class, 'saveReview']);
    Route::get('orders', [StoreController::class, 'orders']);
    Route::post('orders', [StoreController::class, 'store']);
    Route::get('orders/{code}', [StoreController::class, 'showOrder']);
    Route::post('orders/{code}/cancel', [StoreController::class, 'cancelOrder']);
    Route::post('zalo/notify', [StoreController::class, 'notify']);
    // Website bán hàng (docs/WEBSITE.md): đăng nhập riêng, không dùng phiên Zalo
    Route::post('link-code', [StoreWebController::class, 'linkCode']);
    Route::get('web', [StoreWebController::class, 'show']);
    Route::get('web/moved', [StoreWebController::class, 'moved']);
    Route::post('web/login', [StoreWebController::class, 'login']);
    Route::get('web/me', [StoreWebController::class, 'me']);
    Route::delete('web/me', [StoreWebController::class, 'destroy']);
    Route::post('web/logout', [StoreWebController::class, 'logout']);
    Route::post('web/claim', [StoreWebController::class, 'claim']);
    Route::post('web/link', [StoreWebController::class, 'link']);
    Route::post('web/orders', [StoreController::class, 'storeWeb']);
    Route::post('web/lookup', [StoreController::class, 'lookup']);
    Route::post('web/cancel', [StoreController::class, 'cancelWeb']);
});

// ---------------------------------------------------------------- quản trị (README.md)
Route::prefix('admin')->middleware('api.rule')->group(function () {
    Route::post('login', [SessionController::class, 'login']);
    Route::middleware('token:admin')->group(function () {
        Route::post('logout', [SessionController::class, 'logout']);

        Route::apiResource('accounts', AccountController::class);
        Route::post('accounts/{account}/renew', [AccountController::class, 'renew']);
        Route::delete('accounts/{account}/renewals/{renewal}', [AccountController::class, 'undoRenewal'])->whereNumber('renewal');
        Route::delete('accounts/{account}/devices/{device}', [AccountController::class, 'removeDevice']);
        Route::delete('accounts/{account}/shops/{shop}', [AccountController::class, 'removeShop'])->whereNumber('shop');
        Route::get('revenue', [PaymentController::class, 'revenue']);
        Route::get('payments', [PaymentController::class, 'index']);
        Route::post('payments/{payment}/apply', [PaymentController::class, 'apply'])->whereNumber('payment');
        Route::delete('payments/{payment}', [PaymentController::class, 'ignore'])->whereNumber('payment');
        Route::post('payments/{payment}/restore', [PaymentController::class, 'restore'])->whereNumber('payment');
        Route::post('payments/{payment}/order', [PaymentController::class, 'attach'])->whereNumber('payment');
        Route::get('pay-settings', [PaymentController::class, 'settings']);
        Route::put('pay-settings', [PaymentController::class, 'update']);
        Route::post('pay-settings/key', [PaymentController::class, 'newKey']);
        Route::get('posts', [AdminPostController::class, 'index']);
        Route::get('posts/summary', [AdminPostController::class, 'summary']);

        Route::apiResource('batches', BatchController::class)->except('show');
        Route::post('batches/{batch}/activate', [BatchController::class, 'activate']);

        Route::apiResource('products', ProductController::class);
        Route::put('products/{product}/contents/{batch}', [ProductController::class, 'contents']);
        Route::put('products/{product}/media', [ProductController::class, 'media']);
        Route::post('products/{product}/drive', [ProductController::class, 'drive']);

        Route::put('products/{product}/retail', [AdminStoreController::class, 'product']);
        Route::get('store/products', [AdminStoreController::class, 'products']);
        Route::get('store/orders', [AdminStoreController::class, 'orders']);
        Route::get('store/orders/{order}', [AdminStoreController::class, 'order'])->whereNumber('order');
        Route::post('store/orders/confirm', [AdminStoreController::class, 'confirmOrders']);
        Route::get('store/waiting', [AdminStoreController::class, 'waiting']);
        Route::get('store/report', [StoreReportController::class, 'show']);
        Route::get('store/report/orders', [StoreReportController::class, 'orders']);
        Route::patch('store/orders/{order}', [AdminStoreController::class, 'updateOrder'])->whereNumber('order');
        Route::get('store/customers', [AdminStoreController::class, 'customers']);
        Route::get('store/reviews', [AdminStoreController::class, 'reviews']);
        Route::patch('store/reviews/{review}', [AdminStoreController::class, 'updateReview'])->whereNumber('review');
        Route::post('store/customers/erase', [AdminStoreController::class, 'eraseCustomer']);
        Route::post('store/customers/contact', [AdminStoreController::class, 'contactCustomer']);
        Route::post('store/customers/stop', [AdminStoreController::class, 'stopCustomer']);
        Route::post('store/orders/{order}/receiver', [AdminStoreController::class, 'heldReceiver'])->whereNumber('order');
        Route::get('store/rewards', [AdminStoreController::class, 'rewards']);
        Route::post('store/rewards', [AdminStoreController::class, 'saveReward']);
        Route::put('store/rewards/{reward}', [AdminStoreController::class, 'saveReward'])->whereNumber('reward');
        Route::delete('store/rewards/{reward}', [AdminStoreController::class, 'deleteReward'])->whereNumber('reward');
        Route::get('store/coupons', [AdminStoreController::class, 'coupons']);
        Route::post('store/coupons', [AdminStoreController::class, 'saveCoupon']);
        Route::put('store/coupons/{coupon}', [AdminStoreController::class, 'saveCoupon'])->whereNumber('coupon');
        Route::delete('store/coupons/{coupon}', [AdminStoreController::class, 'deleteCoupon'])->whereNumber('coupon');
        Route::get('store/categories', [AdminStoreController::class, 'categories']);
        Route::post('store/categories', [AdminStoreController::class, 'saveCategory']);
        Route::put('store/categories/{category}', [AdminStoreController::class, 'saveCategory'])->whereNumber('category');
        Route::delete('store/categories/{category}', [AdminStoreController::class, 'deleteCategory'])->whereNumber('category');
        Route::get('store/banners', [AdminStoreController::class, 'banners']);
        Route::post('store/banners', [AdminStoreController::class, 'saveBanner']);
        Route::put('store/banners/{banner}', [AdminStoreController::class, 'saveBanner'])->whereNumber('banner');
        Route::delete('store/banners/{banner}', [AdminStoreController::class, 'deleteBanner'])->whereNumber('banner');
        Route::get('store/articles', [ArticleController::class, 'index']);
        Route::get('store/articles/plants', [ArticleController::class, 'plants']);
        Route::post('store/articles', [ArticleController::class, 'save']);
        Route::post('store/articles/preview', [ArticleController::class, 'preview']);
        Route::put('store/articles/{article}', [ArticleController::class, 'save'])->whereNumber('article');
        Route::delete('store/articles/{article}', [ArticleController::class, 'delete'])->whereNumber('article');
        Route::get('store/settings', [AdminStoreController::class, 'settings']);
        Route::put('store/settings', [AdminStoreController::class, 'update']);
        Route::get('store/site', [StoreSiteController::class, 'show']);
        Route::put('store/site', [StoreSiteController::class, 'update']);
        Route::post('store/telegram', [AdminStoreController::class, 'telegram']);
        Route::post('store/zalo-messages', [AdminStoreController::class, 'zaloMessages']);
        Route::post('store/test-token', [AdminStoreController::class, 'testToken']);

        Route::get('settings', [SettingController::class, 'show']);
        Route::put('settings', [SettingController::class, 'update']);
        Route::put('settings/google', [SettingController::class, 'google']);
        Route::post('settings/google/check', [SettingController::class, 'googleCheck']);
        Route::post('backup', [BackupController::class, 'create']);
        Route::get('test-data', [TestDataController::class, 'index']);
        Route::post('test-data/delete', [TestDataController::class, 'delete']);
        Route::put('plans', [SettingController::class, 'plans']);
        Route::get('notices', [SettingController::class, 'notices']);
        Route::put('notices', [SettingController::class, 'saveNotices']);

        Route::get('apis', [ApiController::class, 'index']);
        Route::put('apis', [ApiController::class, 'update']);
        Route::get('security', [SecurityController::class, 'show']);
        Route::put('security', [SecurityController::class, 'update']);
        Route::post('security/blocks', [SecurityController::class, 'block']);
        Route::delete('security/blocks/{block}', [SecurityController::class, 'unblock'])->whereNumber('block');
        Route::delete('security/sessions/{session}', [SecurityController::class, 'endSession'])->whereNumber('session');
        Route::delete('security/app-sessions', [SecurityController::class, 'endAppSessions']);
        Route::post('security/two-step', [SecurityController::class, 'startTwoStep']);
        Route::put('security/two-step', [SecurityController::class, 'enableTwoStep']);
        Route::delete('security/two-step', [SecurityController::class, 'disableTwoStep']);

        Route::get('devices', [DeviceController::class, 'index']);
        Route::get('logs', [LogController::class, 'index']);
        Route::get('logs/summary', [LogController::class, 'summary']);
        Route::get('server-errors', [LogController::class, 'errors']);
        Route::delete('server-errors/{error}', [LogController::class, 'resolve'])->whereNumber('error');
        Route::get('log-files', [LogController::class, 'files']);

        Route::get('app-settings', [AppSettingController::class, 'show']);
        Route::put('app-settings', [AppSettingController::class, 'update']);
    });
});
