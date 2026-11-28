<?php

use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

    Route::get('activity', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('activity/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::post('activity/{task}/retry', [TaskController::class, 'retry'])->name('tasks.retry');
});

require __DIR__.'/settings.php';
