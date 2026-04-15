<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\Api\ChatController as ApiChatController;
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
        Route::get('/chat', [ChatController::class, 'index'])->name('chatPage');

        Route::prefix('api/chat')->name('api.chat.')->group(function () {
            Route::get('/', [ApiChatController::class, 'index'])->name('index');
            Route::post('/', [ApiChatController::class, 'store'])->name('store');
            Route::get('/{conversation}/messages', [ApiChatController::class, 'showMessages'])->name('showMessages');
            Route::post('/{conversation}/messages', [ApiChatController::class, 'storeMessage'])->name('storeMessage');
            Route::delete('/{conversation}', [ApiChatController::class, 'destroy'])->name('destroy');
        });
    });

Route::middleware(['auth'])->group(function () {
    Route::get('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
});

require __DIR__ . '/settings.php';
