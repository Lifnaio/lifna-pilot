<?php

namespace App\Providers;

use App\Services\CurrentOrganisation;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Password::defaults(fn () => Password::min(12)->max(255));

        View::composer('components.layouts.app', function ($view) {
            $user = auth()->user();

            $view->with([
                'currentOrganisation' => $user ? app(CurrentOrganisation::class)->for($user) : null,
                'organisations' => $user?->organisations()->orderByDesc('personal')->orderBy('name')->get() ?? collect(),
            ]);
        });
    }
}
