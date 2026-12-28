{{-- The last good result beside the current one: pictures where there are any, and the same facts in words either way. --}}
@props(['comparison'])
<section aria-labelledby="comparison" data-comparison="{{ $comparison['kind'] }}">
    <h2 id="comparison" class="mb-2 text-sm font-semibold text-fg">Before and now</h2>
    <div class="grid gap-4 sm:grid-cols-2">
        @foreach (['good', 'current'] as $side)
            @php($shown = $comparison[$side])
            <figure class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                @isset($shown['shot'])<div class="border-b border-line"><x-testing.shot :name="$shown['shot']" /></div>@endisset
                <figcaption class="px-4 py-3 text-sm">
                    <p class="font-medium text-fg">{{ $shown['label'] }}</p>
                    <p class="text-xs text-fg-muted"><code class="font-mono">{{ $shown['commit'] }}</code> · {{ now()->subMinutes($shown['when'])->diffForHumans() }}</p>
                    <dl class="mt-2 space-y-1">@foreach ($shown['facts'] as [$label, $value])<div class="flex justify-between gap-4"><dt class="text-fg-muted">{{ $label }}</dt><dd class="text-right text-fg">{{ $value }}</dd></div>@endforeach</dl>
                </figcaption>
            </figure>
        @endforeach
    </div>
</section>
