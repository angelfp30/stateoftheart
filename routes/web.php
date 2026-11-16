<?php

use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::post('projects/{project}/documents', [DocumentController::class, 'store'])->name('projects.documents.store');
    Route::resource('projects', ProjectController::class)->except('update');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
});

require __DIR__.'/settings.php';
