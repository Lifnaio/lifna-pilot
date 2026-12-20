@props([
    'author',
    'time' => null,
    'user' => null, // a User for a person's photo or initial
    'icon' => null, // an Iconify name for an automated author: Pilot, GitHub, Jira
    'tone' => 'neutral', // neutral | pilot: only changes the avatar
    'meta' => null, // a short note after the time, e.g. "Fix and push"
    'pilot' => false, // Pilot's own turns show the Lifna Pilot tile, as designed
])
{{--
    A turn in the conversation: a row on the page, not a bubble, so long plans and code stay full width.
    On phones the avatar sits in the heading line instead of a gutter, so nothing is indented.
--}}
<article {{ $attributes->merge(['class' => 'sm:flex sm:gap-3']) }} aria-label="{{ $author }}{{ $time ? ', '.$time : '' }}">
    <div class="hidden flex-shrink-0 pt-0.5 sm:block" aria-hidden="true">
        @if ($pilot)
            <x-lifna::product-icon :symbol="\Lifnaio\LifnaUi\Brand::SYMBOLS['pilot']" size="lg" />
        @elseif ($icon)
            <span @class(['flex h-8 w-8 items-center justify-center rounded-full', 'bg-accent-solid text-accent-on' => $tone === 'pilot', 'border border-line bg-subtle text-fg-muted' => $tone !== 'pilot'])><iconify-icon icon="{{ $icon }}" class="text-base"></iconify-icon></span>
        @else
            <x-avatar :user="$user" class="h-8 w-8 rounded-full bg-subtle text-xs font-medium text-fg-muted" />
        @endif
    </div>
    <div class="min-w-0 flex-1">
        <p class="flex flex-wrap items-center gap-x-2 text-sm">
            <span class="sm:hidden" aria-hidden="true">
                @if ($pilot)
                    <x-lifna::product-icon :symbol="\Lifnaio\LifnaUi\Brand::SYMBOLS['pilot']" size="sm" />
                @elseif ($icon)
                    <span @class(['flex h-5 w-5 items-center justify-center rounded-full', 'bg-accent-solid text-accent-on' => $tone === 'pilot', 'border border-line bg-subtle text-fg-muted' => $tone !== 'pilot'])><iconify-icon icon="{{ $icon }}" class="text-xs"></iconify-icon></span>
                @else
                    <x-avatar :user="$user" class="h-5 w-5 rounded-full bg-subtle text-2xs font-medium text-fg-muted" />
                @endif
            </span>
            <span class="font-medium text-fg">{{ $author }}</span>
            @if ($time)
                <span class="text-xs text-fg-muted">{{ $time }}</span>
            @endif
            @if ($meta)
                <span class="text-xs text-fg-muted">{{ $meta }}</span>
            @endif
        </p>
        <div class="mt-1 min-w-0 text-sm leading-6 text-fg">{{ $slot }}</div>
    </div>
</article>
