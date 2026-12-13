<?php

use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GitHubConnectionController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\OrganisationSwitchController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectRepositoryController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/organisations/{organisation}/switch', OrganisationSwitchController::class)->name('organisations.switch');
    Route::get('/teams/create', [TeamController::class, 'create'])->name('teams.create');
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');

    Route::get('/settings/members', [MemberController::class, 'index'])->name('members.index');
    Route::patch('/settings/members/{member}', [MemberController::class, 'update'])->name('members.update');
    Route::delete('/settings/members/{member}', [MemberController::class, 'destroy'])->name('members.destroy');

    Route::resource('projects', ProjectController::class)->only(['index', 'create', 'store', 'show']);
    Route::resource('projects.repositories', ProjectRepositoryController::class)->only(['create', 'store', 'destroy'])->scoped();

    Route::get('/settings/ai', [AiSettingsController::class, 'show'])->name('settings.ai');
    Route::put('/settings/ai', [AiSettingsController::class, 'update'])->name('settings.ai.update');
    Route::delete('/settings/ai', [AiSettingsController::class, 'destroy'])->name('settings.ai.destroy');

    Route::post('/github/connect', [GitHubConnectionController::class, 'start'])->name('github.connect');
    Route::get('/github/setup', [GitHubConnectionController::class, 'setup'])->name('github.setup');
    Route::get('/github/callback', [GitHubConnectionController::class, 'callback'])->name('github.callback');
});
