<?php

use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationKeyController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\MessagingKeyController;
use Illuminate\Support\Facades\Route;

// Messaging (Phase 3, backend plan §3). Logged in only.

Route::middleware('user.jwt')->group(function () {
    // Keys and the recovery-PIN backup (BE-3.3, plan §3.11)
    Route::get('/messaging/keys/me', [MessagingKeyController::class, 'me']);
    Route::post('/messaging/keys', [MessagingKeyController::class, 'store']);
    Route::get('/messaging/keys/backup', [MessagingKeyController::class, 'backup']);
    // PIN attempts and password checks share the `key-unlock` limit (per user and per IP).
    Route::post('/messaging/keys/backup/unlock', [MessagingKeyController::class, 'unlock'])->middleware('throttle:key-unlock');
    Route::post('/messaging/keys/reset', [MessagingKeyController::class, 'reset'])->middleware('throttle:key-unlock');

    Route::get('/users/{id}/public-key', [MessagingKeyController::class, 'publicKey'])->whereNumber('id');
    Route::post('/conversations/{id}/keys', [ConversationKeyController::class, 'store'])->whereNumber('id');

    // Conversations and messages (BE-3.5)
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::get('/conversations/with/{userId}', [ConversationController::class, 'with'])->whereNumber('userId');
    Route::get('/conversations/{id}', [ConversationController::class, 'show'])->whereNumber('id');
    Route::post('/conversations/{id}/read', [ConversationController::class, 'read'])->whereNumber('id');
    Route::patch('/conversations/{id}/state', [ConversationController::class, 'updateState'])->whereNumber('id');
    Route::delete('/conversations/{id}', [ConversationController::class, 'destroy'])->whereNumber('id');

    Route::get('/conversations/{id}/messages', [MessageController::class, 'index'])->whereNumber('id');
    Route::get('/conversations/{id}/messages/changes', [MessageController::class, 'changes'])->whereNumber('id');
    Route::get('/messages/unread-count', [MessageController::class, 'unreadCount']);
    Route::patch('/messages/{id}', [MessageController::class, 'update'])->whereNumber('id')->middleware('throttle:messages-send');
    Route::delete('/messages/{id}', [MessageController::class, 'destroy'])->whereNumber('id');

    // Sending needs a complete profile (BE-3.8, decision FQ1) and is rate limited (plan §3.10).
    Route::middleware('profile.complete')->group(function () {
        Route::post('/conversations', [ConversationController::class, 'store'])
            ->middleware(['throttle:conversations-start', 'throttle:messages-send']);
        Route::post('/conversations/{id}/messages', [MessageController::class, 'store'])
            ->whereNumber('id')
            ->middleware('throttle:messages-send');
    });
});
