<?php

use App\Http\Controllers\Api\Admin\CompanyController as AdminCompanyController;
use App\Http\Controllers\Api\Admin\CustomerImportController as AdminCustomerImportController;
use App\Http\Controllers\Api\Admin\PaymentPlaceController as AdminPaymentPlaceController;
use App\Http\Controllers\Api\Admin\PlanController as AdminPlanController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\JarController;
use App\Http\Controllers\Api\JarTransactionController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RouteController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\PayController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

// Razorpay -> us: plan renewals and subscription changes (signature-checked, no login).
Route::post('/billing/webhook', [BillingController::class, 'webhook']);

// Public branding: the browser loads the manifest and icons without the app's login token.
Route::get('/branding', [BrandingController::class, 'platform']);
Route::get('/manifest.webmanifest', [BrandingController::class, 'platformManifest']);
Route::get('/companies/{slug}/branding', [BrandingController::class, 'company']);
Route::get('/companies/{slug}/manifest.webmanifest', [BrandingController::class, 'manifest']);
Route::get('/companies/{slug}/icons/{kind}.png', [BrandingController::class, 'icon']);
// Payment QR page + image for udhari WhatsApp messages (public: the customer opens the link).
Route::get('/pay/{slug}', [PayController::class, 'page'])->middleware('throttle:60,1');
Route::get('/companies/{slug}/pay-qr.png', [PayController::class, 'qr'])->middleware('throttle:60,1');

// Daily reminder job (Vercel Cron). Idempotent: only sends due reminders, each once.
Route::get('/cron/reminders', [NotificationController::class, 'cron'])->middleware('throttle:10,1');

// Any logged-in user (company users and the super admin).
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::put('/me/password', [AuthController::class, 'changePassword']);
});

// Super-admin panel: manage the companies using the platform.
Route::middleware(['auth:sanctum', 'super.admin'])->prefix('admin')->controller(AdminCompanyController::class)->group(function () {
    Route::get('/overview', 'overview');
    Route::get('/companies', 'index');
    Route::post('/companies', 'store');
    Route::get('/companies/{company}', 'show');
    Route::put('/companies/{company}', 'update');
    Route::delete('/companies/{company}', 'destroy');
    Route::delete('/companies/{company}/payments/{payment}', 'deletePayment');
    Route::post('/companies/{company}/suspend', 'suspend');
    Route::post('/companies/{company}/activate', 'activate');
    Route::post('/companies/{company}/owner-password', 'resetOwnerPassword');
    Route::post('/companies/{company}/impersonate', 'impersonate');
    Route::post('/companies/{company}/logo', 'uploadLogo');
    Route::delete('/companies/{company}/logo', 'removeLogo');
    Route::get('/audit', 'auditLog');
});
Route::middleware(['auth:sanctum', 'super.admin'])->prefix('admin')->group(function () {
    Route::apiResource('plans', AdminPlanController::class)->only(['index', 'store', 'update', 'destroy']);
    // Customers from the shop's old software: preview saves nothing, import is all or nothing.
    Route::post('/companies/{company}/customers/import/preview', [AdminCustomerImportController::class, 'preview']);
    Route::post('/companies/{company}/customers/import', [AdminCustomerImportController::class, 'store']);
    // Where plan money goes (offline payments pick one); switched off, never deleted.
    Route::get('/payment-places', [AdminPaymentPlaceController::class, 'index']);
    Route::post('/payment-places', [AdminPaymentPlaceController::class, 'store']);
    Route::put('/payment-places/{place}', [AdminPaymentPlaceController::class, 'update']);
    // Older offline payments with no place: list them and set the place.
    Route::get('/payments/unplaced', [AdminPaymentPlaceController::class, 'unplaced']);
    Route::put('/payments/{payment}/place', [AdminPaymentPlaceController::class, 'assign']);
});

// The business app: every query below only sees the user's own company.
Route::middleware(['auth:sanctum', 'company', 'role.access'])->group(function () {
    Route::get('/dashboard', DashboardController::class);

    Route::get('/customers/{customer}/ledger', [CustomerController::class, 'ledger']);
    Route::apiResource('customers', CustomerController::class);

    // Invoice numbers on customer bills and manual bills.
    Route::get('/invoices/peek', [InvoiceController::class, 'peek']);
    Route::post('/invoices', [InvoiceController::class, 'store']);

    // Delivery boys: the owner manages them; a delivery boy reads his own day.
    Route::get('/staff', [StaffController::class, 'index']);
    Route::post('/staff', [StaffController::class, 'store']);
    Route::put('/staff/{staff}', [StaffController::class, 'update']);
    Route::get('/staff/{staff}/summary', [StaffController::class, 'summary']);
    Route::get('/delivery/summary', [StaffController::class, 'mine']);

    Route::get('/jars', [JarController::class, 'index']);
    Route::get('/jars/summary', [JarController::class, 'summary']);
    Route::post('/jars', [JarController::class, 'store']);
    Route::post('/jars/adjust', [JarController::class, 'adjust']);
    Route::put('/jars/{jar}', [JarController::class, 'update']);

    Route::apiResource('jar-transactions', JarTransactionController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::apiResource('payments', PaymentController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::apiResource('expenses', ExpenseController::class)->only(['index', 'store', 'destroy']);

    Route::prefix('reports')->controller(ReportController::class)->group(function () {
        Route::get('/daily', 'daily');
        Route::get('/weekly', 'weekly');
        Route::get('/monthly', 'monthly');
        Route::get('/cash', 'cash');
        Route::get('/profit', 'profit');
        Route::get('/udhari', 'udhari');
        Route::get('/pending', 'pending');
        Route::get('/jar-status', 'jarStatus');
    });

    // Daily delivery routes (companies with routes switched on).
    Route::get('/routes', [RouteController::class, 'index']);
    Route::get('/routes/{session}', [RouteController::class, 'show']);
    Route::post('/routes/{session}/start', [RouteController::class, 'start']);
    Route::post('/routes/{session}/stops', [RouteController::class, 'add']);
    Route::post('/routes/{session}/order', [RouteController::class, 'order']);
    Route::patch('/route-stops/{stop}', [RouteController::class, 'update']);
    Route::delete('/route-stops/{stop}', [RouteController::class, 'destroy']);

    Route::get('/bookings', [BookingController::class, 'index']);
    Route::get('/bookings/today', [BookingController::class, 'today']);
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::put('/bookings/{booking}', [BookingController::class, 'update']);
    Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/count', [NotificationController::class, 'count']);
    Route::post('/notifications/read', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{reminder}/done', [NotificationController::class, 'done']);
    Route::delete('/notifications/{reminder}', [NotificationController::class, 'destroy']);
    Route::get('/push/key', [NotificationController::class, 'pushKey']);
    Route::post('/push/subscribe', [NotificationController::class, 'subscribe']);
    Route::post('/push/unsubscribe', [NotificationController::class, 'unsubscribe']);

    // Plan & payment. Named billing.*: these stay open after the plan expires, so it can be renewed.
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('/billing/order', [BillingController::class, 'order'])->name('billing.order');
    Route::post('/billing/verify', [BillingController::class, 'verify'])->name('billing.verify');

    Route::get('/settings', [SettingController::class, 'show']);
    Route::put('/settings', [SettingController::class, 'update']);
    Route::post('/settings/logo', [SettingController::class, 'uploadLogo']);
    Route::delete('/settings/logo', [SettingController::class, 'removeLogo']);
    Route::post('/settings/pay-qr', [SettingController::class, 'uploadPayQr']);
    Route::delete('/settings/pay-qr', [SettingController::class, 'removePayQr']);
    Route::get('/settings/stamp', [SettingController::class, 'stamp']);
    Route::post('/settings/stamp', [SettingController::class, 'uploadStamp']);
    Route::delete('/settings/stamp', [SettingController::class, 'removeStamp']);
});
