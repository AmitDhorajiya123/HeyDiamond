<?php

use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\CustomerMarkupApiController;
use App\Http\Controllers\Api\DashboardApiController;
use App\Http\Controllers\Api\DiamondApiController;
use App\Http\Controllers\Api\FeaturedAdApiController;
use App\Http\Controllers\Api\ImportApiController;
use App\Http\Controllers\Api\LocationApiController;
use App\Http\Controllers\Api\UserApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Public authentication routes live outside the auth guard. Every other
| endpoint is protected by Passport plus the tab/permission middleware so
| that access rules are enforced on the server, not only in the UI.
|
*/

// Public Authentication Routes
Route::post('login', [AuthApiController::class, 'login'])->name('api.login');
Route::post('register', [AuthApiController::class, 'register'])->name('api.register');

Route::get('/test', function () {
    return response()->json([
        'success' => true,
        'message' => 'HeyDiamond Laravel API is working!',
    ]);
});

// Protected Routes (Passport auth:api)
Route::middleware('auth:api')->group(function () {
    // Auth profile & logout (available to every authenticated account)
    Route::get('profile', [AuthApiController::class, 'profile'])->name('api.profile');
    Route::post('logout', [AuthApiController::class, 'logout'])->name('api.logout');

    /*
    |----------------------------------------------------------------------
    | Dashboard
    |----------------------------------------------------------------------
    */
    Route::middleware('tab:dashboard')->group(function () {
        Route::get('dashboard/counts', [DashboardApiController::class, 'counts'])->name('dashboard.counts');
        Route::get('featured-ads', [FeaturedAdApiController::class, 'index'])->name('featured-ads.index');
    });

    Route::middleware(['admin', 'tab:dashboard'])->group(function () {
        Route::post('featured-ads', [FeaturedAdApiController::class, 'store'])->name('featured-ads.store');
        Route::delete('featured-ads/{encrypted_id}', [FeaturedAdApiController::class, 'destroy'])->name('featured-ads.destroy');
    });

    /*
    |----------------------------------------------------------------------
    | Inventory (search, filters, DNA, reservations)
    |----------------------------------------------------------------------
    */
    Route::middleware('tab:inventory')->group(function () {
        Route::post('diamonds/search', [DiamondApiController::class, 'index'])->name('diamonds.search');
        Route::post('diamonds/reservations', [DiamondApiController::class, 'reserve'])->name('diamonds.reservations.store');
        Route::get('diamonds/location-options', [DiamondApiController::class, 'locationOptions'])->name('diamonds.location-options');
        Route::get('diamonds', [DiamondApiController::class, 'index'])->name('diamonds.index');
    });

    // The source list is shared by Inventory (filter) and API/FTP Client.
    Route::middleware('tab:api_client,inventory')->group(function () {
        Route::get('diamonds/api-clients', [DiamondApiController::class, 'apiClients'])->name('diamonds.api-clients');
    });

    // Inventory writes are administrator-only actions.
    Route::middleware(['admin', 'tab:inventory'])->group(function () {
        Route::post('diamonds', [DiamondApiController::class, 'store'])->name('diamonds.store');
        Route::put('diamonds/{encrypted_id}', [DiamondApiController::class, 'update'])->name('diamonds.update');
        Route::patch('diamonds/{encrypted_id}', [DiamondApiController::class, 'update'])->name('diamonds.update');
        Route::delete('diamonds/{encrypted_id}', [DiamondApiController::class, 'destroy'])->name('diamonds.destroy');
        Route::post('diamonds/sync', [DiamondApiController::class, 'sync'])->name('diamonds.sync');
    });

    // API client configuration is an administration feature.
    Route::middleware(['admin', 'tab:api_client'])->group(function () {
        Route::post('diamonds/api-clients', [DiamondApiController::class, 'storeApiClient'])->name('diamonds.api-clients.store');
        Route::put('diamonds/api-clients/{encrypted_id}', [DiamondApiController::class, 'updateApiClient'])->name('diamonds.api-clients.update');
        Route::patch('diamonds/api-clients/{encrypted_id}', [DiamondApiController::class, 'updateApiClient'])->name('diamonds.api-clients.update');
        Route::delete('diamonds/api-clients/{encrypted_id}', [DiamondApiController::class, 'destroyApiClient'])->name('diamonds.api-clients.destroy');
    });

    /*
    |----------------------------------------------------------------------
    | Transactions
    |----------------------------------------------------------------------
    */
    Route::middleware('tab:transactions')->group(function () {
        Route::get('diamonds/reservations', [DiamondApiController::class, 'reservations'])->name('diamonds.reservations.index');
        Route::post('diamonds/reservations/export', [\App\Http\Controllers\Api\ReservationExportController::class, 'reservations'])->name('diamonds.reservations.export');
        Route::post('diamonds/reservations/confirm', [DiamondApiController::class, 'confirmReservations'])->name('diamonds.reservations.confirm');
        Route::get('diamonds/transactions', [DiamondApiController::class, 'transactions'])->name('diamonds.transactions.index');
        Route::post('diamonds/transactions/export', [\App\Http\Controllers\Api\ReservationExportController::class, 'transactions'])->name('diamonds.transactions.export');
    });

    // Wildcard diamond route must be registered after every static
    // `diamonds/...` route so it cannot shadow them.
    Route::middleware('tab:inventory')->group(function () {
        Route::get('diamonds/{encrypted_id}', [DiamondApiController::class, 'show'])->name('diamonds.show');
    });

    /*
    |----------------------------------------------------------------------
    | CSV imports (upload/list/delete via API; parse + process via scheduler)
    |----------------------------------------------------------------------
    */
    Route::middleware('tab:imports')->group(function () {
        Route::get('imports', [ImportApiController::class, 'index'])->name('imports.index');
        Route::post('imports', [ImportApiController::class, 'store'])->name('imports.store');
        Route::get('imports/{encrypted_id}', [ImportApiController::class, 'show'])->name('imports.show');
        Route::delete('imports/{encrypted_id}', [ImportApiController::class, 'destroy'])->name('imports.destroy');
        Route::get('imports/{encrypted_id}/export/{type}', [ImportApiController::class, 'export'])->name('imports.export');
    });

    /*
    |----------------------------------------------------------------------
    | Customer markup
    |----------------------------------------------------------------------
    */
    Route::middleware('tab:markup')->group(function () {
        Route::get('customer-markups', [CustomerMarkupApiController::class, 'index'])->name('customer-markups.index');
        Route::get('customer-markups/options', [CustomerMarkupApiController::class, 'options'])->name('customer-markups.options');
        Route::get('customer-markups/{encrypted_id}', [CustomerMarkupApiController::class, 'show'])->name('customer-markups.show');
        Route::put('customer-markups/{encrypted_id}', [CustomerMarkupApiController::class, 'update'])->name('customer-markups.update');
        Route::patch('customer-markups/{encrypted_id}', [CustomerMarkupApiController::class, 'update'])->name('customer-markups.update');
    });

    /*
    |----------------------------------------------------------------------
    | User management / permission administration (admin + users tab)
    |----------------------------------------------------------------------
    */
    Route::middleware(['admin', 'tab:users'])->group(function () {
        Route::get('users', [UserApiController::class, 'index'])->name('users.index');
        Route::get('permissions/catalog', [UserApiController::class, 'permissionCatalog'])->name('permissions.catalog');
        Route::post('users', [UserApiController::class, 'store'])->name('users.store');
        Route::get('users/{encrypted_id}', [UserApiController::class, 'show'])->name('users.show');
        Route::put('users/{encrypted_id}', [UserApiController::class, 'update'])->name('users.update');
        Route::patch('users/{encrypted_id}', [UserApiController::class, 'update'])->name('users.update');
        Route::delete('users/{encrypted_id}', [UserApiController::class, 'destroy'])->name('users.destroy');
        Route::get('users/{encrypted_id}/permissions', [UserApiController::class, 'getPermissions'])->name('users.permissions.show');
        Route::put('users/{encrypted_id}/permissions', [UserApiController::class, 'updatePermissions'])->name('users.permissions.update');
    });

    /*
    |----------------------------------------------------------------------
    | Locations (administrator-only reference data)
    |----------------------------------------------------------------------
    */
    Route::middleware('admin')->apiResource('locations', LocationApiController::class)->parameters([
        'locations' => 'encrypted_id',
    ]);
});

