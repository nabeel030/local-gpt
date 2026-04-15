<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::inertia('/', 'Welcome', [
    'canRegister' => Features::enabled(Features::registration()),
])->name('home');

Route::middleware(['auth', 'verified'])
    ->group(function () {
        Route::inertia('dashboard', 'Dashboard')->name('dashboard');
        Route::get('/chat', [\App\Http\Controllers\ChatController::class, 'index'])->name('chatPage');
        
        // Chat API endpoints
        Route::prefix('api/chat')->group(function () {
            Route::get('conversations', [\App\Http\Controllers\Api\ChatController::class, 'index'])->name('api.chat.conversations.index');
            Route::post('conversations', [\App\Http\Controllers\Api\ChatController::class, 'store'])->name('api.chat.conversations.store');
            Route::delete('conversations/{conversation}', [\App\Http\Controllers\Api\ChatController::class, 'destroy'])->name('api.chat.conversations.destroy');
            Route::get('conversations/{conversation}/messages', [\App\Http\Controllers\Api\ChatController::class, 'showMessages'])->name('api.chat.messages.index');
            Route::post('conversations/{conversation}/messages', [\App\Http\Controllers\Api\ChatController::class, 'storeMessage'])->name('api.chat.messages.store');
        });
    });

Route::middleware(['auth'])->group(function () {
    Route::get('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
});

require __DIR__.'/settings.php';
