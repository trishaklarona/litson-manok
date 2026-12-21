<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\OwnerController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\SummaryController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\RequireRole;
use Illuminate\Support\Facades\Route;

// Public: log in only. There is no public sign-up; the owner creates staff accounts (Owner > Staff).
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    // Wrong passwords are limited per username inside AuthController; this only stops floods from one device
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:30,1');
});

// Language switch (EN | TL): works on the login page too
Route::get('/lang/{locale}', function (string $locale) {
    abort_unless(in_array($locale, \App\Http\Middleware\SetLocale::LOCALES, true), 404);
    session(['locale' => $locale]);

    return back()->withCookie(cookie()->forever('lm-lang', $locale));
})->name('lang');

// Everything else needs a login with an active account
Route::middleware(['auth', EnsureAccountActive::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/account/password', [AuthController::class, 'showPassword']);
    Route::post('/account/password', [AuthController::class, 'updatePassword'])->middleware('throttle:5,1');

    Route::get('/', [BranchController::class, 'dashboard']);
    Route::get('/branch/{id}', [BranchController::class, 'show'])->whereNumber('id');
    Route::post('/add-production', [BranchController::class, 'addProduction']);
    Route::post('/add-inventory', [BranchController::class, 'addInventory']);
    Route::post('/use-inventory', [BranchController::class, 'useInventory']);

    // Staff (and owner): receive deliveries, end-of-day sales count, cash count
    Route::post('/deliveries/{id}/receive', [BranchController::class, 'receiveDelivery'])->whereNumber('id');
    Route::post('/eod', [BranchController::class, 'submitEod']);
    Route::post('/cash', [BranchController::class, 'submitCash']);

    // Commissary (Calauan) staff and owner: Fresh Chicken + Marinade -> Marinated Chicken
    Route::post('/marinate', [BranchController::class, 'marinate']);

    // Owner only
    Route::middleware(RequireRole::class . ':owner')->group(function () {
        Route::get('/summary', [SummaryController::class, 'index']);
        Route::get('/summary/export', [SummaryController::class, 'export']);

        Route::post('/production/{id}/delete', [BranchController::class, 'deleteProduction'])->whereNumber('id');
        Route::post('/inventory/adjust', [BranchController::class, 'adjustStock']);

        Route::get('/owner/verify', [OwnerController::class, 'verify']);
        Route::post('/owner/verify/{id}/approve', [OwnerController::class, 'approve'])->whereNumber('id');
        Route::post('/owner/verify/{id}/reject', [OwnerController::class, 'reject'])->whereNumber('id');
        Route::post('/owner/verify/approve-all', [OwnerController::class, 'approveAll']);

        Route::get('/owner/pricing', [OwnerController::class, 'pricing']);
        Route::post('/owner/pricing', [OwnerController::class, 'updatePricing']);

        Route::get('/owner/deliveries', [OwnerController::class, 'deliveries']);
        Route::post('/owner/deliveries/schedule', [OwnerController::class, 'saveSchedule']);
        Route::post('/owner/deliveries/dispatch', [OwnerController::class, 'dispatchDelivery']);
        Route::post('/owner/deliveries/{id}/cancel', [OwnerController::class, 'cancelDelivery'])->whereNumber('id');

        Route::get('/owner/commissary', [OwnerController::class, 'commissary']);
        Route::post('/owner/commissary/purchase', [OwnerController::class, 'storePurchase']);
        Route::post('/owner/commissary/{id}/adjust', [OwnerController::class, 'adjustCommissary'])->whereNumber('id');

        // Staff accounts (the only way to create one), branches and the access log
        Route::get('/owner/staff', [StaffController::class, 'index']);
        Route::post('/owner/staff', [StaffController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/owner/staff/{id}', [StaffController::class, 'update'])->whereNumber('id');
        Route::post('/owner/staff/{id}/password', [StaffController::class, 'resetPassword'])->whereNumber('id');
        Route::post('/owner/staff/{id}/delete', [StaffController::class, 'destroy'])->whereNumber('id');
        Route::post('/owner/staff/{id}/restore', [StaffController::class, 'restore'])->whereNumber('id');
        Route::post('/owner/staff/access/reviewed', [StaffController::class, 'reviewAccess']);
        Route::post('/owner/staff/access/clear', [StaffController::class, 'clearAccess']);
        Route::get('/owner/staff/access/clear-preview', [StaffController::class, 'clearPreview']);
        Route::get('/owner/staff/access/export', [StaffController::class, 'exportAccess']);
        Route::get('/owner/staff/access/print', [StaffController::class, 'printAccess']);
        Route::post('/owner/branches', [StaffController::class, 'storeBranch']);
        Route::post('/owner/branches/{id}', [StaffController::class, 'updateBranch'])->whereNumber('id');
    });
});
