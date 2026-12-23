{{-- The filters of the overview and the inbox. Each choice applies at once; without scripts, Apply sends the form. --}}
@props(['action', 'filters', 'options', 'show', 'search' => false])
@php
    $labels = ['site' => 'Website', 'repository' => 'Repository', 'environment' => 'Environment', 'category' => 'Category', 'severity' => 'Severity', 'status' => 'Status', 'period' => 'Seen in', 'sort' => 'Sort by'];
    $any = ['site' => 'Every website', 'repository' => 'Every repository', 'environment' => 'Every environment', 'category' => 'Every category', 'severity' => 'Every severity'];
    $chosen = ['site' => $filters->site, 'repository' => $filters->repository, 'environment' => $filters->environment, 'category' => $filters->category?->value, 'severity' => $filters->severity?->value, 'status' => $filters->status, 'period' => $filters->period, 'sort' => $filters->sort];
    $narrowed = collect($show)->filter(fn ($key) => isset($any[$key]) && $chosen[$key] !== null)->count();
@endphp
<form method="GET" action="{{ $action }}" role="search" aria-label="Filter findings" class="mb-6 space-y-2" data-finding-filters>
    @if ($search)
        <x-lifna::search-input name="q" label="Search findings" :value="$filters->search" />
    @endif
    {{-- Phones only, and only with scripts: without them the filters are always shown. --}}
    <button type="button" class="group/filters peer hidden min-h-11 w-full items-center gap-2 rounded-control border border-line-control bg-surface px-3 text-sm text-fg max-sm:[[data-js]_&]:flex" aria-expanded="{{ $narrowed ? 'true' : 'false' }}" aria-controls="finding-filters" data-filters-toggle>
        <iconify-icon icon="lucide:list-filter" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>Filters{{ $narrowed ? ' ('.$narrowed.' chosen)' : '' }}
        <iconify-icon icon="lucide:chevron-down" class="ml-auto text-fg-muted group-aria-expanded/filters:rotate-180" aria-hidden="true"></iconify-icon>
    </button>
    <div id="finding-filters" class="grid gap-2 max-sm:mt-2 sm:grid-cols-3 lg:grid-cols-[repeat(auto-fit,minmax(9rem,1fr))] max-sm:[[data-js]_.peer[aria-expanded=false]~&]:hidden">
        @foreach ($show as $key)
            <div>
                <label for="filter-{{ $key }}" class="mb-1 block text-xs text-fg-muted">{{ $labels[$key] }}</label>
                <x-lifna::select :id="'filter-'.$key" :name="$key === 'q' ? 'q' : $key" data-submit-on-change>
                    @isset($any[$key])<option value="">{{ $any[$key] }}</option>@endisset
                    @foreach ($options[$key] as $value => $label)
                        <option value="{{ $value }}" @selected((string) $chosen[$key] === (string) $value)>{{ $label }}</option>
                    @endforeach
                </x-lifna::select>
            </div>
        @endforeach
    </div>
    <noscript><x-lifna::button size="sm" variant="secondary">Apply</x-lifna::button></noscript>
    @if ($filters->isNarrowed())
        <p class="text-sm"><a href="{{ $action }}" class="font-medium text-fg underline underline-offset-2">Clear filters</a></p>
    @endif
</form>
