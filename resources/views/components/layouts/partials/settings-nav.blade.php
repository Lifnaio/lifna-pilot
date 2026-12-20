{{-- Team settings share one tab strip, so the sidebar keeps a single Settings entry and stays about tasks. --}}
@php
    $tabs = [['Members', 'lucide:users', route('members.index'), request()->routeIs('members.*')]];
    if ($me->can('viewReports', $currentOrganisation)) {
        $tabs[] = ['Usage and spend', 'lucide:chart-column', route('reports.spend'), request()->routeIs('reports.spend*')];
    }
    $tabs[] = ['Jira', 'lucide:ticket', route('settings.jira'), request()->routeIs('settings.jira*')];
    if ($me->can('manageIntegrations', $currentOrganisation)) {
        $tabs[] = ['AI providers', 'lucide:bot', route('settings.ai'), request()->routeIs('settings.ai*')];
        $tabs[] = ['Hosting', 'lucide:server', route('settings.hosting'), request()->routeIs('settings.hosting*')];
        $tabs[] = ['Logs', 'lucide:scroll-text', route('settings.logs'), request()->routeIs('settings.logs*')];
    }
    if (config('pilot.billing.enabled') && $me->can('manageBilling', $currentOrganisation)) {
        $tabs[] = ['Billing', 'lucide:credit-card', route('settings.billing'), request()->routeIs('settings.billing*')];
    }
@endphp

<nav class="-mt-1 mb-6 flex gap-1 overflow-x-auto border-b border-line" aria-label="Settings" data-settings-nav>
    @foreach ($tabs as [$label, $icon, $url, $active])
        <a href="{{ $url }}" @if ($active) aria-current="page" @endif
            @class([
                '-mb-px inline-flex min-h-11 flex-shrink-0 items-center gap-2 whitespace-nowrap border-b-2 px-3 text-sm font-medium',
                'border-fg text-fg' => $active,
                'border-transparent text-fg-muted hover:border-line-strong hover:text-fg' => ! $active,
            ])>
            <iconify-icon icon="{{ $icon }}" aria-hidden="true"></iconify-icon>{{ $label }}
        </a>
    @endforeach
</nav>
