{{-- What the plan does with the Figma designs, first and open: it is what most people look for. --}}
<details class="group/fold" @if ($current) open @endif data-plan-design>
    <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 text-left text-sm sm:min-h-10 [&::-webkit-details-marker]:hidden">
        <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
        <span class="min-w-0 flex-1 truncate font-medium text-fg">Design</span>
        <span class="flex-shrink-0 font-mono text-xs tabular-nums text-fg-muted">{{ count($version->designs) }} {{ str('frame')->plural(count($version->designs)) }}</span>
    </summary>
    <div class="px-4 pb-4 sm:pl-10">
        @if ($snapshots->isNotEmpty())
            <div class="flex flex-wrap items-start gap-3">
                @foreach ($snapshots as $snapshot)
                    <x-figma.frame :project="$project" :task="$task" :design="$snapshot->design" :snapshot="$snapshot" :label="'Used in plan v'.$version->version" fit="h-28 w-auto sm:h-36 max-w-full object-cover object-top" class="max-w-full" />
                @endforeach
            </div>
        @endif
        @if ($section)
            <div class="pilot-prose mt-3.5 text-sm leading-6 text-fg">{!! \App\Services\Tasks\PlanSections::withSwatches($markdown($section['body'])) !!}</div>
        @endif
    </div>
</details>
