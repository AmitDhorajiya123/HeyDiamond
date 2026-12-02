<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DiamondController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('login');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login']);
});
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

Route::middleware(['auth', 'admin', 'prevent-back-history'])->group(function () {
    Route::get('/diamonds', [DiamondController::class, 'index'])->name('diamonds.index');
    Route::get('/diamonds/data', [DiamondController::class, 'data'])->name('diamonds.data');
});

// Legacy manual sync endpoint: keep it available to administrators only.
Route::middleware(['auth', 'admin'])->get('/fetch-diamonds', [DiamondController::class, 'fetchAndStoreDiamonds']);
