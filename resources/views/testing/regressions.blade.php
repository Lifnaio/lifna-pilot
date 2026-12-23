<x-monitoring.page area="testing" title="Testing" pageTitle="Regressions" subtitle="Things that worked, and don't now: the last good result against the latest." current="regressions">
    @if (! $available)<x-testing.unavailable />
    @elseif ($open->isEmpty() && $closed->isEmpty())<x-lifna::card padding="p-0"><x-lifna::empty-state icon="lucide:git-compare" title="No regressions" :level="2" description="Nothing that passed before is failing now, in the tests that have run." /></x-lifna::card>
    @else
        <div class="space-y-4">
            @forelse ($open as $finding)
                @php($comparison = $finding->details['comparison'] ?? null)
                <article class="rounded-card border border-line bg-surface p-4 shadow-surface sm:p-5" data-regression="{{ $finding->key }}" aria-labelledby="regression-{{ $loop->index }}">
                    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
                        <div class="min-w-0 flex-[1_1_16rem]"><h2 id="regression-{{ $loop->index }}" class="text-sm font-semibold text-fg"><a href="{{ $finding->url() }}" class="underline-offset-2 hover:underline">{{ $finding->title }}</a></h2><p class="mt-0.5 text-sm text-fg-muted">{{ $finding->summary }}</p></div>
                        <div class="flex items-center gap-3"><x-monitoring.severity :of="$finding->severity" /><x-monitoring.status :of="$finding->status" /></div>
                    </div>
                    @if ($comparison)
                        <ul role="list" class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                            @foreach (['good', 'current'] as $side)
                                <li class="flex gap-3">@isset($comparison[$side]['shot'])<div class="w-28 flex-shrink-0 self-start overflow-hidden rounded-control border border-line"><x-testing.shot :name="$comparison[$side]['shot']" /></div>@endisset
                                    <div class="min-w-0"><p class="font-medium text-fg">{{ $comparison[$side]['label'] }}</p><p class="text-xs text-fg-muted"><code class="font-mono">{{ $comparison[$side]['commit'] }}</code> · {{ now()->subMinutes($comparison[$side]['when'])->diffForHumans() }}</p>@foreach ($comparison[$side]['facts'] as [$label, $value])<p class="text-xs text-fg-muted">{{ $label }}: <span class="text-fg">{{ $value }}</span></p>@endforeach</div></li>
                            @endforeach
                        </ul>
                    @endif
                    <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line pt-3 text-xs text-fg-muted"><span>{{ $finding->where() }}</span><span>First seen {{ $finding->firstSeen->diffForHumans() }}</span><x-lifna::button size="sm" variant="secondary" class="sm:ml-auto" :href="$finding->url()">Compare and act</x-lifna::button></div>
                </article>
            @empty
                <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No open regressions.</p>
            @endforelse
        </div>
        @if ($closed->isNotEmpty())<section class="mt-8" aria-labelledby="closed"><x-monitoring.heading id="closed" title="Finished or set aside" :count="$closed->count()" /><x-monitoring.finding-list :findings="$closed" caption="Regressions that need nothing now" compact /></section>@endif
    @endif
</x-monitoring.page>
