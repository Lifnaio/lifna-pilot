@php($definition = \App\Services\Reports\DashboardLayout::CARDS[$card])
<section class="group/card relative isolate" data-dashboard-card="{{ $card }}" data-default-column="{{ $definition['column'] }}" aria-label="{{ $definition['title'] }}">
    <div class="pointer-events-none absolute -inset-2 -z-10 hidden rounded-2xl border-2 border-dashed border-purple-300 bg-purple-50/50 group-data-[dragging=true]/card:border-purple-500 group-data-[dragging=true]/card:bg-purple-50/60" data-dashboard-outline></div>
    <div class="relative z-20 mb-2 hidden items-center gap-0.5" data-dashboard-tools>
        <button type="button" class="flex h-7 cursor-grab items-center gap-1.5 rounded-md pl-1 pr-2 text-sm font-medium text-slate-700 hover:bg-white active:cursor-grabbing" data-dashboard-handle aria-label="Drag {{ $definition['title'] }}" title="Drag to move">
            <iconify-icon icon="lucide:grip-vertical" class="text-slate-400"></iconify-icon> {{ $definition['title'] }}
        </button>
        <span class="flex-1"></span>
        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-md text-slate-500 hover:bg-white" data-dashboard-move="up" aria-label="Move {{ $definition['title'] }} up" title="Move up">
            <iconify-icon icon="lucide:arrow-up"></iconify-icon>
        </button>
        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-md text-slate-500 hover:bg-white" data-dashboard-move="down" aria-label="Move {{ $definition['title'] }} down" title="Move down">
            <iconify-icon icon="lucide:arrow-down"></iconify-icon>
        </button>
        <button type="button" class="hidden h-7 w-7 items-center justify-center rounded-md text-slate-500 hover:bg-white lg:flex" data-dashboard-move="across" aria-label="Move {{ $definition['title'] }} to the other column" title="Move to the other column">
            <iconify-icon icon="lucide:arrow-left-right"></iconify-icon>
        </button>
        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-md text-slate-500 hover:bg-red-50 hover:text-red-600" data-dashboard-hide aria-label="Hide {{ $definition['title'] }}" title="Hide">
            <iconify-icon icon="lucide:eye-off"></iconify-icon>
        </button>
    </div>
    <div data-dashboard-body>
        @if ($placeholder)
            <x-lifna::card :title="$definition['title']" :subtitle="$definition['description']">
                <p class="flex items-center gap-2 text-sm text-slate-500"><iconify-icon icon="lucide:info"></iconify-icon> This card fills in once you save your layout.</p>
            </x-lifna::card>
        @else
            @include('dashboard.cards.'.$card)
        @endif
    </div>
</section>
