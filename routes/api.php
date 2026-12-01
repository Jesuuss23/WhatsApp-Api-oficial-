<?php

use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

/*
| API pública v1. Autenticación: «Authorization: Bearer <token>» creado en
| Configuración → API e integraciones. Documentación: docs/api.md
*/

Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::middleware('api.client')->group(function () {
        Route::get('/me', [V1\MetaController::class, 'me']);
        Route::get('/schemas/{name}', [V1\MetaController::class, 'schema'])->where('name', '[a-z0-9.\-]+');
    });

    Route::middleware('api.client:contacts:read')->group(function () {
        Route::get('/contacts', [V1\ContactController::class, 'index']);
        Route::get('/contacts/{contact}', [V1\ContactController::class, 'show'])->whereNumber('contact');
    });
    Route::post('/contacts', [V1\ContactController::class, 'upsert'])->middleware('api.client:contacts:write');

    Route::middleware('api.client:conversations:read')->group(function () {
        Route::get('/conversations', [V1\ConversationController::class, 'index']);
        Route::get('/conversations/{conversation}/messages', [V1\ConversationController::class, 'messages'])->whereNumber('conversation');
    });

    Route::post('/messages', [V1\MessageController::class, 'store'])->middleware('api.client:messages:send');

    Route::middleware('api.client:orders:read')->group(function () {
        Route::get('/orders', [V1\OrderController::class, 'index']);
        Route::get('/orders/{order}', [V1\OrderController::class, 'show'])->whereNumber('order');
    });
});
