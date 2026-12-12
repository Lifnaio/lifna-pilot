<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrganisationSwitchController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/organisations/{organisation}/switch', OrganisationSwitchController::class)->name('organisations.switch');
    Route::resource('projects', ProjectController::class)->only(['index', 'create', 'store', 'show']);
});
