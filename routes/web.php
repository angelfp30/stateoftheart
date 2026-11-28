<?php

use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::post('projects/{project}/documents', [DocumentController::class, 'store'])->name('projects.documents.store');
    Route::get('projects/{project}/documents/{document}/download', [DocumentController::class, 'download'])->scopeBindings()->name('projects.documents.download');
    Route::patch('projects/{project}/documents/{document}/bibliography', [DocumentController::class, 'updateBibliography'])->scopeBindings()->name('projects.documents.bibliography');
    Route::delete('projects/{project}/documents/{document}', [DocumentController::class, 'destroy'])->scopeBindings()->name('projects.documents.destroy');
    Route::resource('projects', ProjectController::class)->except('update');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
});

require __DIR__.'/settings.php';
