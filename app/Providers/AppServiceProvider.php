<?php

namespace App\Providers;

use App\Models\Project;
use App\Models\Task;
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
            $organisation = $user ? app(CurrentOrganisation::class)->for($user) : null;

            $view->with([
                'currentOrganisation' => $organisation,
                'organisations' => $user?->organisations()->orderByDesc('personal')->orderBy('name')->get() ?? collect(),
                'sidebarProjects' => $organisation?->projects()->orderBy('name')->get(['id', 'organisation_id', 'name']) ?? collect(),
                'currentProject' => $currentProject = request()->route('project'),
                'sidebarTasks' => $currentProject instanceof Project
                    ? $currentProject->tasks()->whereNotIn('status', Task::FINISHED)->latest('updated_at')->limit(8)->get(['id', 'project_id', 'title'])
                    : collect(),
            ]);
        });
    }
}
