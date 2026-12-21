{{-- Stand-in for lifna-ui's auth-shell (Lifnaio/lifna-ui#13), copied unchanged. Use <x-lifna::auth-shell> and delete this file once a lifna-ui release includes it. --}}
@props([
    'title', // the page's one heading
    'subtitle' => null,
    'home' => '/', // where the mark links
    'label' => null, // the mark's accessible name when it has no visible text, such as the product name
])
{{-- One sign-in layout for every product: the product's mark, one centred heading and the card on the canvas,
     nothing decorative. Sized for one column of fields; on phones the card keeps its border and fills the width.
     Slots: mark (the product's logo, required; Lifna apps pass <x-lifna-brand::logo>), notice (above the card, such as a demonstration label), after (under the card: "New here? Create an
     account"), footer (privacy and terms links). The app supplies <html>, <head> and the theme script. --}}
<main id="main" {{ $attributes->class(['flex min-h-dvh flex-col items-center bg-canvas px-4 pb-8 pt-10 sm:pt-20']) }} data-lifna-auth-shell>
    <a href="{{ $home }}" @if ($label) aria-label="{{ $label }}" @endif class="rounded-control focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent">
        {{ $mark ?? '' }}
    </a>
    <div class="mt-8 w-full max-w-[25rem]">
        @isset($notice)
            <div class="mb-6">{{ $notice }}</div>
        @endisset
        <h1 class="text-center text-2xl font-semibold tracking-[-0.02em] text-fg">{{ $title }}</h1>
        @if ($subtitle)
            <p class="mt-1.5 text-center text-sm text-fg-muted">{{ $subtitle }}</p>
        @endif
        <div class="mt-6 rounded-card border border-line bg-surface p-5 shadow-surface sm:p-6">
            {{ $slot }}
        </div>
        @isset($after)
            <div class="mt-5 text-center text-sm text-fg-muted">{{ $after }}</div>
        @endisset
    </div>
    @isset($footer)
        <footer class="mt-auto pt-10 text-center text-xs text-fg-subtle">{{ $footer }}</footer>
    @endisset
</main>
