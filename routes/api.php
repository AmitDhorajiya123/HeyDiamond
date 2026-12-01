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

// Route::get('/test-diamond-api-get', [AuthApiController::class, 'testGet']);
// Route::post('/test-diamond-api-post', [AuthApiController::class, 'testPost']);
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application.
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
    // Dashboard counts
    Route::get('dashboard/counts', [DashboardApiController::class, 'counts'])->name('dashboard.counts');
    // Dashboard featured diamond ads (stored in DB)
    Route::get('featured-ads', [FeaturedAdApiController::class, 'index'])->name('featured-ads.index');
    Route::post('featured-ads', [FeaturedAdApiController::class, 'store'])->name('featured-ads.store');
    Route::delete('featured-ads/{encrypted_id}', [FeaturedAdApiController::class, 'destroy'])->name('featured-ads.destroy');
    // Auth profile & logout
    Route::get('profile', [AuthApiController::class, 'profile'])->name('api.profile');
    Route::post('logout', [AuthApiController::class, 'logout'])->name('api.logout');

    // Diamond CRUD API (still uses plain ID for backward compatibility)
    Route::post('diamonds/search', [DiamondApiController::class, 'index'])->name('diamonds.search');
    Route::post('diamonds/reservations', [DiamondApiController::class, 'reserve'])->name('diamonds.reservations.store');
    Route::get('diamonds/transactions', [DiamondApiController::class, 'transactions'])->name('diamonds.transactions.index');
    Route::get('diamonds/location-options', [DiamondApiController::class, 'locationOptions'])->name('diamonds.location-options');
    // API clients (DB driven external API source list)
    Route::get('diamonds/api-clients', [DiamondApiController::class, 'apiClients'])->name('diamonds.api-clients');
    Route::post('diamonds/api-clients', [DiamondApiController::class, 'storeApiClient'])->name('diamonds.api-clients.store');
    Route::put('diamonds/api-clients/{encrypted_id}', [DiamondApiController::class, 'updateApiClient'])->name('diamonds.api-clients.update');
    Route::patch('diamonds/api-clients/{encrypted_id}', [DiamondApiController::class, 'updateApiClient'])->name('diamonds.api-clients.update');
    Route::delete('diamonds/api-clients/{encrypted_id}', [DiamondApiController::class, 'destroyApiClient'])->name('diamonds.api-clients.destroy');

    // CSV imports: upload/list/delete via API; parse + process via scheduler.
    Route::get('imports', [ImportApiController::class, 'index'])->name('imports.index');
    Route::post('imports', [ImportApiController::class, 'store'])->name('imports.store');
    Route::get('imports/{encrypted_id}', [ImportApiController::class, 'show'])->name('imports.show');
    Route::delete('imports/{encrypted_id}', [ImportApiController::class, 'destroy'])->name('imports.destroy');
    Route::get('imports/{encrypted_id}/export/{type}', [ImportApiController::class, 'export'])->name('imports.export');
    Route::apiResource('diamonds', DiamondApiController::class)->parameters([
        'diamonds' => 'encrypted_id',
    ]);
    Route::post('diamonds/sync', [DiamondApiController::class, 'sync'])->name('diamonds.sync');

    // User CRUD API (NOW USES ENCRYPTED ID)
    Route::get('users', [UserApiController::class, 'index'])->name('users.index');
    Route::post('users', [UserApiController::class, 'store'])->name('users.store');
    Route::get('users/{encrypted_id}', [UserApiController::class, 'show'])->name('users.show');
    Route::put('users/{encrypted_id}', [UserApiController::class, 'update'])->name('users.update');
    Route::patch('users/{encrypted_id}', [UserApiController::class, 'update'])->name('users.update');
    Route::delete('users/{encrypted_id}', [UserApiController::class, 'destroy'])->name('users.destroy');

    // Customer-wise markup (global markup applied to every diamond for a customer)
    Route::get('customer-markups', [CustomerMarkupApiController::class, 'index'])->name('customer-markups.index');
    Route::get('customer-markups/options', [CustomerMarkupApiController::class, 'options'])->name('customer-markups.options');
    Route::get('customer-markups/{encrypted_id}', [CustomerMarkupApiController::class, 'show'])->name('customer-markups.show');
    Route::put('customer-markups/{encrypted_id}', [CustomerMarkupApiController::class, 'update'])->name('customer-markups.update');
    Route::patch('customer-markups/{encrypted_id}', [CustomerMarkupApiController::class, 'update'])->name('customer-markups.update');

    // Location CRUD API (still uses plain ID for backward compatibility)
    Route::apiResource('locations', LocationApiController::class)->parameters([
        'locations' => 'encrypted_id',
    ]);

});
