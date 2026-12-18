<?php

use Illuminate\Support\Facades\Route;
use Plugin\FriendInvite\Controllers\AdminController;
use Plugin\FriendInvite\Controllers\TelegramController;

Route::post('api/v1/friend-invite/telegram', [TelegramController::class, 'webhook']);
Route::prefix('api/v1/friend-invite/admin')->middleware('admin')->group(function () {
    Route::get('session', [AdminController::class, 'session']);
    Route::get('state', [AdminController::class, 'state']);
    Route::post('settings', [AdminController::class, 'save']);
    Route::post('cloudflare/lists', [AdminController::class, 'cloudflareLists']);
    Route::post('cloudflare/create', [AdminController::class, 'cloudflareCreate']);
    Route::post('cloudflare/preview', [AdminController::class, 'cloudflarePreview']);
    Route::post('cloudflare/sync', [AdminController::class, 'cloudflareSync']);
    Route::post('create', [AdminController::class, 'create']);
    Route::post('revoke', [AdminController::class, 'revoke']);
    Route::post('debug', [AdminController::class, 'debug']);
    Route::get('preflight', [AdminController::class, 'preflight']);
    Route::post('messages', [AdminController::class, 'messages']);
    Route::post('telegram/forget', [AdminController::class, 'forget']);
    Route::post('telegram/recover', [AdminController::class, 'recover']);
    Route::get('export', [AdminController::class, 'export']);
    Route::post('telegram/connect', [AdminController::class, 'connect']);
    Route::post('telegram/webhook', [AdminController::class, 'changeWebhook']);
    Route::post('telegram/webhook/restore', [AdminController::class, 'restoreWebhook']);
    Route::post('telegram/pair', [AdminController::class, 'pair']);
    Route::post('telegram/unpair', [AdminController::class, 'unpair']);
    Route::post('telegram/disconnect', [AdminController::class, 'disconnect']);
});
