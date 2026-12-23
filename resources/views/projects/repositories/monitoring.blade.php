{{-- What Monitoring and Testing know about one repository, in the row people already use for its site and health. --}}
@php
    $mine = $watching['sites']->filter(fn ($site) => $site->uses($repository->id));
    $found = $watching['findings']->filter(fn ($finding) => $finding->repositories->contains('id', $repository->id));
    $tests = $watching['runs']->filter(fn ($run) => $run->repository->id === $repository->id);
    $cover = $mine->map(fn ($site) => $site->coverage());
@endphp
<x-repository-section title="Monitoring and tests" data-repository-monitoring="{{ $repository->id }}"
    :subtitle="trans_choice('{0} No open findings|{1} :count open finding|[2,*] :count open findings', $found->count()).($mine->isEmpty() ? ' · no website linked' : ' · '.$cover->sum('reporting').' of '.$cover->sum('possible').' checks reporting')">
    <x-slot:actions>
        <x-lifna::button size="sm" variant="secondary" :href="route('monitoring.findings', ['repository' => $repository->id])">Findings</x-lifna::button>
        @if ($canUpdate)<x-lifna::button size="sm" variant="ghost" :href="route('settings.monitoring', ['repository' => $repository->id])">Set up</x-lifna::button>@endif
    </x-slot:actions>
    <div class="grid gap-x-8 gap-y-4 text-sm md:grid-cols-3">
        <div><h4 class="text-xs text-fg-muted">{{ $mine->count() === 1 ? 'Website' : 'Websites' }}</h4>
            <ul class="mt-1 space-y-1.5">@forelse ($mine as $site)<li><x-monitoring.status :of="$site->overall()" :label="$site->name" /><span class="block pl-3.5 text-xs text-fg-muted">{{ $site->overall()->label() }} · {{ implode(', ', $site->environments) }}@if ($site->repositories->count() > 1) · with {{ $site->repositories->reject(fn ($other) => $other->id === $repository->id)->map(fn ($other) => $other->shortName())->join(', ') }}@endif</span></li>@empty<li class="text-fg-muted">None linked</li>@endforelse</ul></div>
        <div><h4 class="text-xs text-fg-muted">Most severe findings</h4>
            <ul class="mt-1 space-y-1.5">@forelse ($found->take(3) as $finding)<li><a href="{{ $finding->url() }}" class="text-fg underline-offset-2 hover:underline">{{ $finding->title }}</a><span class="block text-xs text-fg-muted">{{ $finding->severity->label() }} · {{ $finding->status->label() }}</span></li>@empty<li class="text-fg-muted">None from the checks that are reporting</li>@endforelse</ul></div>
        <div><h4 class="text-xs text-fg-muted">Latest automated tests</h4>
            <ul class="mt-1 space-y-1.5">@forelse ($tests->take(3) as $run)<li><a href="{{ route('testing.runs.show', $run->key) }}" class="text-fg underline-offset-2 hover:underline">{{ $run->name }}</a><span class="block text-xs text-fg-muted">{{ $run->label() }} · {{ $run->startedAt->diffForHumans() }}</span></li>@empty<li class="text-fg-muted">No runs</li>@endforelse</ul></div>
    </div>
</x-repository-section>
