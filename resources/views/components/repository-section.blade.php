@props(['title', 'subtitle' => null, 'flush' => false, 'badge' => null])
{{-- One part of a repository's Health tab: what it is, how it stands and its one action, then the details. --}}
<section {{ $attributes->class(['border-t border-line first:border-t-0']) }}>
    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 px-4 py-3 sm:px-5">
        <div class="min-w-0 flex-[1_1_14rem]">
            <h3 class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">{{ $title }}@if ($badge)<x-lifna::badge :tone="$badge['tone']">{{ $badge['state'] }}</x-lifna::badge>@endif</h3>
            @if ($subtitle)<p class="mt-0.5 text-sm text-fg-muted">{{ $subtitle }}</p>@endif
        </div>
        @isset($actions)<div class="flex flex-shrink-0 items-center gap-2">{{ $actions }}</div>@endisset
    </div>
    @if (trim($slot) !== '')
        <div @class(['px-4 pb-4 sm:px-5' => ! $flush])>{{ $slot }}</div>
    @endif
</section>
