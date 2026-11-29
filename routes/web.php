<?php

use App\Http\Controllers\AnalysisController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ProjectController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', fn (Request $request) => to_route($request->user() ? 'dashboard' : 'login'))->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('projects/{project}/documents', [DocumentController::class, 'store'])->name('projects.documents.store');
    Route::get('projects/{project}/documents/{document}/download', [DocumentController::class, 'download'])->scopeBindings()->name('projects.documents.download');
    Route::patch('projects/{project}/documents/{document}/bibliography', [DocumentController::class, 'updateBibliography'])->scopeBindings()->name('projects.documents.bibliography');
    Route::delete('projects/{project}/documents/{document}', [DocumentController::class, 'destroy'])->scopeBindings()->name('projects.documents.destroy');
    Route::post('projects/{project}/analyses', [AnalysisController::class, 'store'])->name('projects.analyses.store');
    Route::get('projects/{project}/analyses/{analysis}', [AnalysisController::class, 'show'])->scopeBindings()->name('projects.analyses.show');
    Route::post('projects/{project}/analyses/{analysis}/start', [AnalysisController::class, 'start'])->scopeBindings()->name('projects.analyses.start');
    Route::get('projects/{project}/analyses/{analysis}/download/{format}', [AnalysisController::class, 'download'])->scopeBindings()->whereIn('format', ['docx', 'html', 'json'])->name('projects.analyses.download');
    Route::resource('projects', ProjectController::class)->except('update');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
});

require __DIR__.'/settings.php';
