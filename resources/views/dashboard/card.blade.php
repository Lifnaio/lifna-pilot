@php($definition = \App\Services\Reports\DashboardLayout::CARDS[$card])
<section class="group/card relative isolate" data-dashboard-card="{{ $card }}" data-default-column="{{ $definition['column'] }}" aria-label="{{ $definition['title'] }}">
    <div class="pointer-events-none absolute -inset-2 -z-10 hidden rounded-card border-2 border-dashed border-accent-line bg-accent-soft/50 group-data-[dragging=true]/card:border-accent group-data-[dragging=true]/card:bg-accent-soft/60" data-dashboard-outline></div>
    <div class="relative z-20 mb-2 hidden items-center gap-0.5" data-dashboard-tools>
        <button type="button" class="flex h-7 cursor-grab items-center gap-1.5 rounded-control pl-1 pr-2 text-sm font-medium text-fg-muted hover:bg-surface active:cursor-grabbing" data-dashboard-handle aria-label="Drag {{ $definition['title'] }}" title="Drag to move">
            <iconify-icon icon="lucide:grip-vertical" class="text-fg-subtle"></iconify-icon> {{ $definition['title'] }}
        </button>
        <span class="flex-1"></span>
        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-control text-fg-muted hover:bg-surface" data-dashboard-move="up" aria-label="Move {{ $definition['title'] }} up" title="Move up">
            <iconify-icon icon="lucide:arrow-up"></iconify-icon>
        </button>
        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-control text-fg-muted hover:bg-surface" data-dashboard-move="down" aria-label="Move {{ $definition['title'] }} down" title="Move down">
            <iconify-icon icon="lucide:arrow-down"></iconify-icon>
        </button>
        <button type="button" class="hidden h-7 w-7 items-center justify-center rounded-control text-fg-muted hover:bg-surface lg:flex" data-dashboard-move="across" aria-label="Move {{ $definition['title'] }} to the other column" title="Move to the other column">
            <iconify-icon icon="lucide:arrow-left-right"></iconify-icon>
        </button>
        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-control text-fg-muted hover:bg-danger-soft hover:text-danger-fg" data-dashboard-hide aria-label="Hide {{ $definition['title'] }}" title="Hide">
            <iconify-icon icon="lucide:eye-off"></iconify-icon>
        </button>
    </div>
    <div data-dashboard-body>
        @if ($placeholder)
            <x-lifna::card :level="2" :title="$definition['title']" :subtitle="$definition['description']">
                <p class="flex items-center gap-2 text-sm text-fg-muted"><iconify-icon icon="lucide:info"></iconify-icon> This card fills in once you save your layout.</p>
            </x-lifna::card>
        @else
            @include('dashboard.cards.'.$card)
        @endif
    </div>
</section>
