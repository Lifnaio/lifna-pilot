{{--
    One settings navigation, You then Team (decided 21 Dec 2026). A left list from lg up; on smaller
    screens the Settings index shows it as a full-width list and each page has a Back link to it.
--}}
@php
    $me = auth()->user();
    $team = $currentOrganisation ?? app(\App\Services\CurrentOrganisation::class)->for($me);
    $phone ??= false;
    $groups = ['You' => [
        ['account', 'Account', 'lucide:circle-user-round', route('settings.account')],
        ['security', 'Sign-in and security', 'lucide:shield-check', route('settings.security')],
        ['notifications', 'Notifications', 'lucide:bell', route('settings.notifications')],
    ]];
    if ($team) {
        $items = [['members', 'Members', 'lucide:users', route('members.index')]];
        if (Route::has('settings.defaults')) {
            $items[] = ['defaults', 'Repository defaults', 'lucide:sliders-horizontal', route('settings.defaults')];
        }
        $items[] = ['workflows', 'Workflows', 'lucide:workflow', route('settings.workflows')];
        if ($me->can('manageIntegrations', $team)) {
            $items[] = ['ai', 'AI providers', 'lucide:sparkles', route('settings.ai')];
        }
        $items[] = ['integrations', 'Integrations', 'lucide:plug', route('settings.integrations')];
        if ($me->can('viewReports', $team)) {
            $items[] = ['spend', 'Usage and spend', 'lucide:chart-column', route('reports.spend')];
        }
        if (config('pilot.billing.enabled') && $me->can('manageBilling', $team)) {
            $items[] = ['billing', 'Plan and billing', 'lucide:credit-card', route('settings.billing')];
        }
        $groups['Team · '.$team->name] = $items;
    }
@endphp
<nav aria-label="Settings" @class(['w-full lg:w-52 lg:flex-shrink-0', 'max-lg:hidden' => ! $phone]) data-settings-nav>
    @foreach ($groups as $group => $items)
        <p @class(['mb-1 truncate px-2.5 text-xs font-medium text-fg-muted', 'mt-5' => ! $loop->first])>{{ $group }}</p>
        <ul @class(['divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface' => $phone, 'space-y-0.5' => ! $phone])>
            @foreach ($items as [$key, $label, $icon, $url])
                @php($active = ($current ?? '') === $key)
                <li>
                    <a href="{{ $url }}" @if ($active) aria-current="page" @endif @class([
                        'group relative flex items-center gap-2.5 px-2.5 text-sm transition-colors',
                        'min-h-12' => $phone,
                        'min-h-8 rounded-control' => ! $phone,
                        'bg-subtle font-medium text-fg' => $active,
                        'text-fg-muted hover:bg-subtle hover:text-fg' => ! $active,
                    ])>
                        @if ($active)
                            <span class="absolute bottom-2 left-0 top-2 w-[2px] rounded-r-full bg-accent" aria-hidden="true"></span>
                        @endif
                        <iconify-icon icon="{{ $icon }}" @class(['text-base', 'text-fg' => $active, 'text-fg-muted' => ! $active]) aria-hidden="true"></iconify-icon>
                        <span class="min-w-0 flex-1">{{ $label }}</span>
                        @if ($phone)
                            <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    @endforeach
</nav>
