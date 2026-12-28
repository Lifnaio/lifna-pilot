<?php

namespace App\Services\Navigation;

use App\Models\Organisation;
use App\Models\User;
use App\Services\Monitoring\Monitoring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * The one list of settings pages, Personal then Team, shared by the settings sidebar, its phone
 * drawer and the phone index, so the three can never disagree. Pages a person may not use are left
 * out here, before anything renders them; the pages themselves still authorise on the server.
 */
class SettingsNavigation
{
    /** Where Back to tasks returns to: the last task page, list or filter the person had open. */
    public const TASKS_URL = 'pilot.tasks_url';

    /**
     * @return array{personal: list<array{key: string, label: string, icon: string, url: string}>, team: list<array{key: string, label: string, icon: string, url: string}>}
     */
    public function groups(User $user, ?Organisation $team): array
    {
        $personal = [
            $this->item('account', 'Account', 'lucide:circle-user-round', route('settings.account')),
            $this->item('security', 'Sign-in and security', 'lucide:shield-check', route('settings.security')),
            $this->item('notifications', 'Notifications', 'lucide:bell', route('settings.notifications')),
        ];

        if (! $team) {
            return ['personal' => $personal, 'team' => []];
        }

        $items = [$this->item('members', 'Members', 'lucide:users', route('members.index'))];
        if (Route::has('settings.defaults') && $user->can('createProject', $team)) {
            $items[] = $this->item('defaults', 'Repository defaults', 'lucide:sliders-horizontal', route('settings.defaults'));
        }
        $items[] = $this->item('workflows', 'Workflows', 'lucide:workflow', route('settings.workflows'));
        if ($user->can('manageIntegrations', $team)) {
            $items[] = $this->item('ai', 'AI providers', 'lucide:sparkles', route('settings.ai'));
        }
        $items[] = $this->item('integrations', 'Integrations', 'lucide:plug', route('settings.integrations'));
        if (Monitoring::enabled() && $user->can('manageIntegrations', $team)) {
            $items[] = $this->item('monitoring', 'Monitoring', 'lucide:activity', route('settings.monitoring'));
        }
        if ($user->can('viewReports', $team)) {
            $items[] = $this->item('spend', 'Usage and spend', 'lucide:chart-column', route('reports.spend'));
        }
        if (config('pilot.billing.enabled') && $user->can('manageBilling', $team)) {
            $items[] = $this->item('billing', 'Plan and billing', 'lucide:credit-card', route('settings.billing'));
        }

        return ['personal' => $personal, 'team' => $items];
    }

    /**
     * Remembers the page someone was working on before they open Settings, so Back to tasks puts
     * them back where they were: the open task, or the list with its search and filters. Only a
     * full page that loaded counts, never a form post, a fragment or an error page.
     */
    public function rememberTasksPage(Request $request, int $status, ?string $contentType): void
    {
        if (! $request->isMethod('GET') || $request->ajax() || $request->prefetch() || ! $request->hasSession() || $status !== 200
            || ! str_contains((string) $contentType, 'text/html')
            || ! $request->routeIs('dashboard', 'tasks.index', 'tasks.new', 'tasks.create', 'projects.tasks.show', 'repositories.index')) {
            return;
        }

        $request->session()->put(self::TASKS_URL, $request->fullUrl());
    }

    public function tasksUrl(Request $request): string
    {
        $url = $request->hasSession() ? $request->session()->get(self::TASKS_URL) : null;

        // Only ever a page of this app, whatever ended up in the session.
        return is_string($url) && ($url === url('/') || str_starts_with($url, url('/').'/')) ? $url : route('dashboard');
    }

    public function isSettings(Request $request): bool
    {
        return $request->routeIs('settings.*', 'members.*', 'reports.*', 'projects.settings');
    }

    /** @return array{key: string, label: string, icon: string, url: string} */
    private function item(string $key, string $label, string $icon, string $url): array
    {
        return ['key' => $key, 'label' => $label, 'icon' => $icon, 'url' => $url];
    }
}
