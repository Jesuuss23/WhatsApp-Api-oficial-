<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\TwoFactorController;
use Illuminate\Support\Facades\Route;

/*
| El registro público está deshabilitado: solo un administrador crea usuarios.
*/

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:10,1');

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.store');
});

// Entrar con Google (solo usuarios existentes).
Route::middleware('guest')->group(function () {
    Route::get('auth/google/redirect', [\App\Http\Controllers\Auth\GoogleController::class, 'redirect'])->name('google.redirect');
    Route::get('auth/google/callback', [\App\Http\Controllers\Auth\GoogleController::class, 'callback'])->middleware('throttle:10,1')->name('google.callback');
});

// Enlace de emergencia generado en el servidor (php artisan security:emergency-access).
Route::get('emergency/{token}', \App\Http\Controllers\Auth\EmergencyAccessController::class)->middleware('throttle:5,1')->name('emergency.access');

// Confirmación del correo de respaldo (enlace firmado; funciona sin sesión).
Route::get('backup-email/verify/{user}/{hash}', [\App\Http\Controllers\Auth\BackupEmailController::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('backup-email.verify');

// Segundo factor: paso del código al iniciar sesión.
Route::middleware('guest')->group(function () {
    Route::get('two-factor', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('two-factor', [TwoFactorController::class, 'verifyChallenge'])->middleware('throttle:10,1');
});

Route::middleware('auth')->group(function () {
    Route::get('two-factor/setup', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
    Route::post('two-factor/setup', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('two-factor.confirm');
    Route::post('two-factor/recovery-codes', [TwoFactorController::class, 'regenerateCodes'])->middleware('throttle:6,1')->name('two-factor.recovery-codes');
    Route::delete('two-factor', [TwoFactorController::class, 'disable'])->middleware('throttle:6,1')->name('two-factor.disable');
});

Route::middleware('auth')->group(function () {
    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store'])->middleware('throttle:6,1');

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
});
