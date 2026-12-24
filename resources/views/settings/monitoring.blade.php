@php
    $C = \App\Services\Monitoring\Capabilities::class;
    $S = \App\Enums\MonitorState::class;
@endphp
<x-settings-page current="monitoring" title="Monitoring" subtitle="What each check does. The team's settings apply everywhere unless a repository has its own.">
    @unless ($editable)
        <x-lifna::alert tone="neutral" class="mb-6" :live="false">You can read these settings but not change them here yet. Vulnerable packages are scanned by each repository's workflow, and performance by site watching under <a href="{{ route('settings.defaults') }}" class="font-medium underline">Repository defaults</a>.</x-lifna::alert>
    @else
        <p class="mb-4 flex items-start gap-1.5 text-xs text-fg-muted" data-simulated><iconify-icon icon="lucide:flask-conical" class="mt-px flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon><span>Simulated. Saving changes what this demonstration shows and starts nothing.</span></p>
    @endunless

    <form method="GET" action="{{ route('settings.monitoring') }}" class="mb-6 max-w-sm">
        <x-lifna::label for="monitoring-repository">Settings for</x-lifna::label>
        <x-lifna::select id="monitoring-repository" name="repository" data-submit-on-change>
            <option value="">The whole team</option>
            @foreach ($repositories as $each)<option value="{{ $each->id }}" @selected($repository?->is($each))>{{ $each->full_name }}</option>@endforeach
        </x-lifna::select>
        <noscript><x-lifna::button variant="secondary" class="mt-2">Show</x-lifna::button></noscript>
    </form>

    @foreach ($categories as $category)
        <section class="mb-8" aria-labelledby="settings-{{ $category->value }}">
            <h2 id="settings-{{ $category->value }}" class="mb-2 text-sm font-semibold text-fg">{{ $category->label() }}@if ($category === \App\Enums\MonitoringCategory::Business) <span class="font-normal text-fg-muted">(optional, seen by owners and admins)</span>@endif</h2>
            <div class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                @foreach ($C::in($category) as $key => $capability)
                    @php
                        $own = $settings[$key];
                        $states = $sites->map(fn ($site) => $site->state($key));
                        $reporting = $states->filter(fn ($state) => $state->isReporting())->count();
                        $lost = $states->filter(fn ($state) => $state === $S::Disconnected)->count();
                        $supported = $states->reject(fn ($state) => $state === $S::Unsupported)->count();
                        $connection = $supported === 0 ? 'No website here supports it' : 'Reporting on '.$reporting.' of '.$supported.($lost ? ', '.$lost.' disconnected' : '');
                        $last = $sites->filter(fn ($site) => $site->state($key)->isReporting())->max('checkedAt');
                    @endphp
                    <x-lifna::disclosure :id="$key" :title="$capability['label']" :framed="false" :summary="($own['enabled'] ? $C::MODES[$own['mode']][0].' · '.lcfirst($C::FREQUENCIES[$own['frequency']]) : 'Off').($repository ? ($own['own'] ? ' · own settings' : ' · follows the team') : '')">
                        <x-slot:aside><span class="text-xs text-fg-muted">{{ $connection }}</span></x-slot:aside>
                        <div class="border-t border-line px-4 py-4 sm:px-5">
                            <p class="max-w-prose text-sm text-fg-muted">{{ $capability['description'] }}</p>
                            <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                                <div><dt class="text-xs text-fg-muted">Reads from</dt><dd class="text-fg">{{ implode(', ', $capability['sources']) }}</dd></div>
                                <div><dt class="text-xs text-fg-muted">Available in this version</dt><dd class="text-fg">{{ $capability['built'] ? 'Yes' : 'Planned: shown here with simulated data only' }}</dd></div>
                                <div><dt class="text-xs text-fg-muted">Last successful check</dt><dd class="text-fg">{{ $last?->diffForHumans() ?? 'None yet' }}</dd></div>
                                <div><dt class="text-xs text-fg-muted">Estimated use</dt><dd class="text-fg">{{ $capability['usage'] }}</dd></div>
                            </dl>
                            @if ($editable)
                                <form method="POST" action="{{ route('settings.monitoring.update', $key) }}" class="mt-4 space-y-4 border-t border-line pt-4">
                                    @csrf @method('PUT')
                                    @if ($repository)<input type="hidden" name="repository" value="{{ $repository->id }}">@endif
                                    <input type="hidden" name="enabled" value="0">
                                    <x-lifna::checkbox name="enabled" value="1" :checked="$own['enabled']" label="Run this check" />
                                    <div class="grid gap-4 sm:grid-cols-3">
                                        @foreach (['frequency' => ['How often', $C::FREQUENCIES], 'sensitivity' => ['Sensitivity', $C::SENSITIVITIES], 'notify' => ['Notify people about', $C::NOTIFY]] as $field => [$label, $options])
                                            <div><x-lifna::label :for="$key.'-'.$field">{{ $label }}</x-lifna::label>
                                                <x-lifna::select :id="$key.'-'.$field" :name="$field">@foreach ($options as $value => $text)<option value="{{ $value }}" @selected($own[$field] === $value)>{{ $text }}</option>@endforeach</x-lifna::select></div>
                                        @endforeach
                                    </div>
                                    <fieldset>
                                        <legend class="mb-1 text-sm font-medium text-fg">When it finds something</legend>
                                        @foreach ($C::MODES as $mode => [$label, $what])<x-lifna::radio name="mode" :id="$key.'-mode-'.$mode" :value="$mode" :checked="$own['mode'] === $mode" :label="$label" :description="$what" />@endforeach
                                        <p class="mt-1 text-xs text-fg-muted">No choice lets Pilot approve a plan, merge or deploy, or do more than the repository's workflow and AI policy allow.</p>
                                    </fieldset>
                                    <div class="flex flex-wrap gap-2">
                                        <x-lifna::button size="sm">Save<span class="sr-only"> {{ $capability['label'] }}</span></x-lifna::button>
                                        @if ($repository && $own['own'])<x-lifna::button size="sm" variant="secondary" name="follow_team" value="1">Follow the team's settings</x-lifna::button>@endif
                                    </div>
                                </form>
                            @endif
                        </div>
                    </x-lifna::disclosure>
                @endforeach
            </div>
        </section>
    @endforeach
</x-settings-page>
