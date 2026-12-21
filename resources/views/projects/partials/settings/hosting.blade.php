@php
    $connectedProviders = collect($hostingProviders)->filter(fn ($provider, $key) => $hostingConnections->has($key));
    $previewed = $repositories->filter(fn ($r) => $r->hosting_site_id !== null);
    $watched = $repositories->filter(fn ($r) => (bool) $r->watch_site);
    $hostingSummary = 'Previews for '.$previewed->count().' of '.$repositories->count().' · '.($watched->isEmpty() ? 'no live site watched' : 'live site watched on '.$watched->count());
@endphp
<x-ui.disclosure id="hosting" :level="2" :framed="false" title="Hosting" :summary="$hostingSummary" :open="\Illuminate\Support\Str::startsWith((string) old('form'), ['hosting-', 'watch-'])" data-defaults-section="hosting">
    <div class="space-y-4 bg-canvas/60 px-4 py-4 sm:px-5">
        <p class="text-sm text-fg-muted">
            Link each repository to the hosting project that deploys it, so tasks show their preview site and Pilot can watch the live site.
            The team's hosting tokens are in <a href="{{ route('settings.hosting') }}" class="font-medium text-accent-fg hover:underline">Hosting settings</a>.
        </p>

    <x-lifna::card :level="2" title="Preview sites" subtitle="Each task shows the preview environment for its branch or pull request." padding="p-0" data-hosting-settings>
        @if ($connectedProviders->isEmpty())
            <p class="px-5 pb-5 text-sm text-fg-muted">
                No hosting is connected for this team yet.
                <a href="{{ route('settings.hosting') }}" class="font-medium text-accent-fg hover:underline">Connect {{ collect($hostingProviders)->map->name()->join(', ', ' or ') }}</a> first.
            </p>
        @else
            @foreach ($repositories as $repository)
                <div class="space-y-3 border-t border-line px-5 py-5">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-fg">
                        <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-fg-subtle"></iconify-icon>{{ $repository->full_name }}
                        @if ($repository->hosting_site_id && ($linked = $hostingProviders[$repository->hosting_provider] ?? null))
                            <x-lifna::badge tone="success">{{ $repository->hosting_site_name ?: $repository->hosting_site_id }} on {{ $linked->name() }}</x-lifna::badge>
                        @endif
                    </h3>
                    @foreach ($connectedProviders as $key => $provider)
                        @php($mine = old('form') === "hosting-{$repository->id}-{$key}")
                        <form method="POST" action="{{ route('projects.repositories.hosting', [$project, $repository]) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="form" value="hosting-{{ $repository->id }}-{{ $key }}">
                            <input type="hidden" name="provider" value="{{ $key }}">
                            <x-lifna::label for="site_id-{{ $repository->id }}-{{ $key }}">{{ $provider->name() }} project ID</x-lifna::label>
                            <div class="flex flex-wrap items-start gap-2">
                                <div class="min-w-0 flex-1">
                                    <x-lifna::input id="site_id-{{ $repository->id }}-{{ $key }}" name="site_id" maxlength="64" spellcheck="false" class="font-mono"
                                        :value="$mine ? old('site_id') : ($repository->hosting_provider === $key ? $repository->hosting_site_id : '')" :invalid="$mine && $errors->has('site_id')" />
                                </div>
                                <x-lifna::button variant="secondary" icon="lucide:link">Save link</x-lifna::button>
                            </div>
                            @if ($mine)
                                <x-lifna::field-error :messages="$errors->get('site_id')" />
                            @endif
                            <p class="mt-1 text-xs text-fg-muted">
                                @if ($key === 'upsun')
                                    The ID is in the project's address in the Upsun Console, or run <code>upsun project:info id</code>.
                                @elseif ($key === 'vallic')
                                    Use the project's machine name, as in the console address or <code>vallic.yaml</code>, or its number. Vallic Cloud has no pull request environments, so Pilot shows the development environment that tracks the task's branch.
                                @elseif ($key === 'lifna')
                                    Use the site's slug, as in its Lifna address: <code>/sites/your-site</code>.
                                @endif
                                Leave it empty and save to unlink.
                            </p>
                        </form>
                    @endforeach
                </div>
            @endforeach
        @endif
    </x-lifna::card>

    <x-lifna::card :level="2" id="site-watch" class="scroll-mt-6" title="Watch the live site" subtitle="Pilot checks the production site every 15 minutes and raises problems early, such as memory or disk filling up, more errors, or slower pages." padding="p-0" data-site-watch>
        @foreach ($repositories as $repository)
            @php($mine = old('form') === 'watch-'.$repository->id)
            <div class="space-y-3 border-t border-line px-5 py-5">
                <h3 class="flex items-center gap-2 text-sm font-semibold text-fg">
                    <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-fg-subtle"></iconify-icon>{{ $repository->full_name }}
                    @if ($watchable[$repository->id])
                        <x-lifna::badge :tone="$repository->watch_site ? 'success' : 'neutral'">{{ $repository->watch_site ? 'On' : 'Off' }}</x-lifna::badge>
                    @endif
                </h3>
                @if (! $watchable[$repository->id])
                    @if ($repository->hosting_site_id && ($linked = $hostingProviders[$repository->hosting_provider] ?? null))
                        <p class="text-sm text-fg-muted">Pilot can't read live site numbers from {{ $linked->name() }} yet. Link this repository to an Upsun project to watch its site.</p>
                    @else
                        <p class="text-sm text-fg-muted">Link this repository to an Upsun project above first. Pilot reads the site's numbers with the same read-only token.</p>
                    @endif
                @else
                    <form method="POST" action="{{ route('projects.repositories.watch', [$project, $repository]) }}" class="space-y-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="form" value="watch-{{ $repository->id }}">
                        @php($watch = (string) ($mine ? old('watch_site') : (int) $repository->watch_site))
                        <fieldset>
                            <legend class="sr-only">Site watching</legend>
                            <div class="flex flex-wrap gap-4 text-sm text-fg-muted">
                                <label class="inline-flex items-center gap-2"><input type="radio" name="watch_site" value="1" @checked($watch === '1') class="text-accent-fg focus:ring-accent"> On</label>
                                <label class="inline-flex items-center gap-2"><input type="radio" name="watch_site" value="0" @checked($watch === '0') class="text-accent-fg focus:ring-accent"> Off</label>
                            </div>
                            @if ($mine)
                                <x-lifna::field-error :messages="$errors->get('watch_site')" />
                            @endif
                        </fieldset>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <x-lifna::label for="watch_log_level-{{ $repository->id }}">Log entries that count</x-lifna::label>
                                @php($level = $mine ? old('watch_log_level') : $repository->watch_log_level)
                                <x-lifna::select id="watch_log_level-{{ $repository->id }}" name="watch_log_level" class="block w-full rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                                    <option value="warning" @selected($level === 'warning')>Warnings and above</option>
                                    <option value="error" @selected($level === 'error')>Errors and above</option>
                                    <option value="critical" @selected($level === 'critical')>Critical only</option>
                                </x-lifna::select>
                            </div>
                            <div>
                                <x-lifna::label for="watch_sensitivity-{{ $repository->id }}">Sensitivity</x-lifna::label>
                                @php($sensitivity = $mine ? old('watch_sensitivity') : $repository->watch_sensitivity)
                                <x-lifna::select id="watch_sensitivity-{{ $repository->id }}" name="watch_sensitivity" class="block w-full rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                                    <option value="low" @selected($sensitivity === 'low')>Low: only clear problems</option>
                                    <option value="normal" @selected($sensitivity === 'normal')>Normal</option>
                                    <option value="high" @selected($sensitivity === 'high')>High: raise problems earlier</option>
                                </x-lifna::select>
                            </div>
                        </div>
                        <p class="text-xs text-fg-muted">Pilot only counts log entries; it doesn't read or keep what they say. Normal raises memory or CPU above 85 to 90% of the limit, disk 80% full or full within 14 days, 2% of requests failing, errors at three times the usual rate, and pages twice as slow as usual and over a second.</p>
                        @if ($repository->watch_checked_at)
                            <p @class(['text-xs', 'text-danger-fg' => $repository->watch_error, 'text-fg-muted' => ! $repository->watch_error])>
                                Last checked {{ $repository->watch_checked_at->diffForHumans() }}{{ $repository->watch_error ? ': '.$repository->watch_error : '.' }}
                            </p>
                        @endif
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:check">Save site watching</x-lifna::button>
                    </form>
                @endif
            </div>
        @endforeach
    </x-lifna::card>
    </div>
</x-ui.disclosure>
