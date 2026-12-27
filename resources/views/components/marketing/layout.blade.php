@props([
    'title',
    'description',
    'product',
    'nav' => [],
    'signIn' => null,
    'cta' => null,
    'footerLinks' => [],
    'schema' => null,
    'legal' => null,
    'assets' => ['resources/css/app.css'],
])
@php
    // The product's marketing pages for signed-out visitors. lifna.io is the ecosystem site and links here;
    // these pages link back to it and to the other product.
    $sites = [
        ['lifna.io', 'https://lifna.io', false],
        ['Cloud', 'https://cloud.lifna.io', $product === 'Cloud'],
        ['Pilot', 'https://pilot.lifna.io', $product === 'Pilot'],
    ];
@endphp
<!DOCTYPE html>
<html lang="en-GB">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-lifna::theme-script />
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ url()->current() }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Lifna {{ $product }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <x-favicon />
    {{-- Each app passes the entry points it builds; head holds anything else it needs, such as its icon loader. --}}
    @vite($assets)
    {{ $head ?? '' }}
    @if ($schema)
        <script type="application/ld+json">{!! json_encode(['@context' => 'https://schema.org', ...$schema], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
    @endif
    @stack('marketing-schema')
</head>

<body class="min-h-screen bg-canvas font-sans text-fg antialiased">
    <a href="#main"
        class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-control focus:bg-surface focus:px-4 focus:py-2">Skip to
        content</a>
    <div class="border-b border-line">
        <nav aria-label="Lifna sites" class="mx-auto flex max-w-6xl gap-4 px-6 py-1.5 text-xs">
            @foreach ($sites as [$label, $href, $current])
                <a href="{{ $href }}" @if ($current) aria-current="true" @endif @class([
                    'hover:text-fg',
                    'font-medium text-fg' => $current,
                    'text-fg-subtle' => !$current,
                ])>{{ $label }}</a>
            @endforeach
        </nav>
    </div>
    <header class="sticky top-0 z-40 border-b border-line bg-canvas/95 backdrop-blur">
        <nav aria-label="Main" class="mx-auto flex h-16 max-w-6xl items-center gap-8 px-6">
            <a href="{{ url('/') }}" class="flex items-center gap-2.5 text-[17px]" aria-label="Lifna {{ $product }} home">
                <x-marketing.product-tile :product="$product" />
                <span><span class="font-semibold tracking-tight">lifna</span> <span class="text-fg-muted">{{ $product }}</span></span>
            </a>
            <ul class="hidden flex-1 items-center gap-6 text-sm text-fg-muted lg:flex">
                @foreach ($nav as [$label, $href, $current])
                    <li><a href="{{ $href }}" @if ($current) aria-current="page" @endif
                            @class(['hover:text-fg', 'font-medium text-fg' => $current])>{{ $label }}</a></li>
                @endforeach
            </ul>
            <div class="ml-auto flex items-center gap-3 lg:ml-0">
                @if ($signIn)
                    <a href="{{ $signIn }}" class="hidden text-sm text-fg-muted hover:text-fg sm:inline">Sign in</a>
                @endif
                @if ($cta)
                    <x-lifna::button :href="$cta[1]">{{ $cta[0] }}</x-lifna::button>
                @endif
                <button type="button" class="inline-flex items-center rounded-control border border-line-strong bg-surface p-2 lg:hidden" aria-expanded="false"
                    aria-controls="marketing-menu" data-marketing-menu-button>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        aria-hidden="true">
                        <path d="M4 7h16M4 12h16M4 17h16"></path>
                    </svg>
                    <span class="sr-only">Menu</span>
                </button>
            </div>
        </nav>
        <div id="marketing-menu" class="hidden border-t border-line px-6 pb-4 lg:hidden" data-marketing-menu>
            <ul class="mx-auto max-w-6xl">
                @foreach ($nav as [$label, $href, $current])
                    <li><a href="{{ $href }}" @if ($current) aria-current="page" @endif
                            class="block border-b border-line py-3 text-[15px]">{{ $label }}</a></li>
                @endforeach
                @if ($signIn)
                    <li><a href="{{ $signIn }}" class="block py-3 text-[15px]">Sign in</a></li>
                @endif
            </ul>
        </div>
    </header>

    <main id="main">{{ $slot }}</main>

    <footer class="border-t border-line">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-x-8 gap-y-4 px-6 py-8 text-[13px] text-fg-subtle">
            <p><span class="font-semibold text-fg">lifna</span> {{ $product }} · part of <a href="https://lifna.io" class="hover:text-fg">lifna.io</a></p>
            <ul class="flex flex-wrap gap-x-5 gap-y-2">
                @foreach ($footerLinks as [$label, $href])
                    <li><a href="{{ $href }}" class="hover:text-fg">{{ $label }}</a></li>
                @endforeach
            </ul>
            <x-lifna::theme-toggle />
        </div>
        @if ($legal)
            <p class="mx-auto max-w-6xl px-6 pb-8 text-xs text-fg-subtle">{{ $legal }}</p>
        @endif
    </footer>

    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        (function() {
            var button = document.querySelector('[data-marketing-menu-button]'),
                menu = document.querySelector('[data-marketing-menu]');
            if (!button || !menu) return;
            var set = function(open) {
                button.setAttribute('aria-expanded', String(open));
                menu.classList.toggle('hidden', !open);
            };
            button.addEventListener('click', function() {
                set(button.getAttribute('aria-expanded') !== 'true');
            });
            // A link to a section of the same page leaves the menu covering what it scrolled to.
            menu.addEventListener('click', function(e) {
                if (e.target.closest('a')) set(false);
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') {
                    set(false);
                    button.focus();
                }
            });
        })();
    </script>
</body>

</html>
