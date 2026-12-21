{{--
    The Settings index on phones: the same Personal and Team list as the settings sidebar, as full-width
    rows. Wide screens never show it; they open Account with the sidebar beside it.
--}}
@php
    $me = auth()->user();
    $currentOrganisation ??= app(\App\Services\CurrentOrganisation::class)->for($me);
    $groups = app(\App\Services\Navigation\SettingsNavigation::class)->groups($me, $currentOrganisation);
@endphp
<nav aria-label="Settings" class="w-full" data-settings-nav>
    @foreach (['personal' => 'Personal', 'team' => $currentOrganisation ? 'Team · '.$currentOrganisation->name : 'Team'] as $group => $heading)
        @continue (! $groups[$group])
        <h2 @class(['mb-1 px-2.5 text-xs font-medium text-fg-muted [overflow-wrap:anywhere]', 'mt-5' => ! $loop->first])>{{ $heading }}</h2>
        <ul class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">
            @foreach ($groups[$group] as $item)
                <li>
                    <a href="{{ $item['url'] }}" class="flex min-h-12 items-center gap-2.5 px-3 text-sm text-fg transition-colors hover:bg-subtle" data-settings-link="{{ $item['key'] }}">
                        <iconify-icon icon="{{ $item['icon'] }}" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        <span class="min-w-0 flex-1">{{ $item['label'] }}</span>
                        <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    </a>
                </li>
            @endforeach
        </ul>
    @endforeach
</nav>
