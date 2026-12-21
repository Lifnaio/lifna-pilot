<?php

use App\Http\Controllers\Demo\DemoGuideController;
use App\Http\Controllers\Demo\SimulatedGitHubController;
use App\Http\Controllers\Demo\SimulatedJiraController;
use App\Http\Middleware\EnsureDemoMode;
use Illuminate\Support\Facades\Route;

// Always defined, so route caching gives the same routes whether or not the build saw PILOT_DEMO; EnsureDemoMode answers 404 when it is off.
Route::middleware(['web', EnsureDemoMode::class, 'auth'])->prefix('demo')->name('demo.')->group(function () {
    Route::get('/', [DemoGuideController::class, 'guide'])->name('guide');
    Route::get('/outbox', [DemoGuideController::class, 'outbox'])->name('outbox');
    Route::get('/preview/{site}/{environment}', [DemoGuideController::class, 'preview'])->name('preview');
    Route::get('/external/{kind}', [DemoGuideController::class, 'external'])->name('external');

    Route::get('/github/{owner}/{repo}/pull/{number}', [SimulatedGitHubController::class, 'show'])->whereNumber('number')->name('github.pull');
    Route::post('/github/{owner}/{repo}/pull/{number}/{action}', [SimulatedGitHubController::class, 'act'])->whereNumber('number')
        ->whereIn('action', SimulatedGitHubController::ACTIONS)->name('github.pull.act');

    Route::get('/jira', [SimulatedJiraController::class, 'index'])->name('jira.site');
    Route::get('/jira/browse/{key}', [SimulatedJiraController::class, 'show'])->name('jira.ticket');
    Route::post('/jira/browse/{key}', [SimulatedJiraController::class, 'update'])->name('jira.ticket.update');
});
