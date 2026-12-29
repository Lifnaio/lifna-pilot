<x-settings-page current="integrations" title="Integrations" :subtitle="'Services Pilot connects to for '.$organisation->name.'. Nothing is contacted unless it is set up here.'">
    <div class="space-y-6" data-integrations>
        @foreach ($groups as $group => $rows)
            <section aria-labelledby="integrations-{{ $loop->index }}">
                <h2 id="integrations-{{ $loop->index }}" class="mb-2 text-sm font-semibold text-fg">{{ $group }}</h2>
                <ul class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                    @foreach ($rows as $row)
                        @php([$icon, $name, $detail, $tone, $state, $url] = $row)
                        <li class="flex flex-wrap items-center gap-x-4 gap-y-1.5 px-4 py-3" data-integration="{{ $name }}">
                            <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-control border border-line" aria-hidden="true">
                                <x-lifna::brand-logo :brand="$icon" />
                            </span>
                            <div class="min-w-0 flex-[1_1_12rem]">
                                <p class="text-sm font-medium text-fg">{{ $name }} <span class="text-xs font-normal text-fg-muted">· {{ $row['mine'] ? 'your own account' : 'whole team' }}</span></p>
                                <p class="mt-0.5 text-xs text-fg-muted">{{ $detail }}</p>
                            </div>
                            <span class="inline-flex items-center gap-1.5 text-xs text-fg-muted"><span aria-hidden="true" class="inline-flex"><x-lifna::status-dot :tone="$tone" size="sm" /></span>{{ $state }}</span>
                            @if ($row['can'])
                                <x-lifna::button :href="$url" size="sm" variant="secondary"><span>{{ $tone === 'neutral' ? 'Set up' : 'Manage' }}<span class="sr-only"> {{ $name }}</span></span></x-lifna::button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <p class="text-xs text-fg-muted">Only owners and admins can set up GitHub, hosting and logs. Everyone links their own {{ $groups->has('Design') ? 'Jira, GitLab and Figma' : 'Jira and GitLab' }} accounts.</p>
    </div>
</x-settings-page>
