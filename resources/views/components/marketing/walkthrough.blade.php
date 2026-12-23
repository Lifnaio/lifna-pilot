@props(['w', 'flat' => false])
@php
    // A short walkthrough with demo data: while it is on screen, steps advance every 3.6 s and stop at the last one.
    // Moving between steps by hand pauses it, and reduced motion turns autoplay off. The steps are also listed as
    // text underneath.
    $tone = [
        'ok' => ['bg-success', 'text-success-fg'],
        'progress' => ['border-2 border-accent', 'text-accent-fg'],
        'waiting' => ['border-2 border-fg-subtle', 'text-fg-muted'],
        'bad' => ['bg-danger', 'text-danger-fg'],
    ];
    $n = count($w['steps']);
@endphp
<figure class="m-0" data-walkthrough>
    <div @class([
        'overflow-hidden rounded-card border border-line bg-surface',
        'shadow-overlay' => !$flat,
    ])>
        <div class="flex items-center gap-3 border-b border-line px-4 py-3">
            <x-marketing.product-tile :product="$w['product']" :size="20" />
            <span @class([
                'hidden whitespace-nowrap font-mono text-xs text-fg-subtle',
                'md:inline' => !$flat,
                '2xl:inline' => $flat,
            ])>@isset($w['brand'])<x-lifna::brand-logo :brand="$w['brand']" size="xs" class="mr-1.5 inline-block align-[-2px]" />@endisset{{ $w['context'] }}</span>
            <figcaption class="min-w-0 flex-1 truncate text-sm font-medium">{{ $w['title'] }}</figcaption>
            @foreach ($w['steps'] as $i => $s)
                <span
                    class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full border border-line px-2 py-0.5 text-xs {{ $tone[$s['tone']][1] }} [&[hidden]]:hidden"
                    data-step-badge @if ($i) hidden @endif><span class="box-border h-2 w-2 rounded-full {{ $tone[$s['tone']][0] }}"
                        aria-hidden="true"></span>{{ $s['badge'] }}</span>
            @endforeach
        </div>
        <div class="flex gap-1.5 px-4 pt-1.5" role="group" aria-label="Steps">
            @foreach ($w['steps'] as $i => $s)
                <button type="button" class="group flex min-w-0 flex-1 flex-col justify-center rounded-control py-1.5 text-left [@media(pointer:coarse)]:min-h-11"
                    aria-label="Step {{ $i + 1 }}, {{ $s['label'] }}: {{ $s['tab'] }}" data-state="{{ $i ? 'upcoming' : 'current' }}"
                    @if ($i === 0) aria-current="step" @endif data-step-button>
                    <span class="flex h-1.5 w-full items-center" aria-hidden="true"><span
                            class="block h-[3px] w-full rounded-full bg-accent group-data-[state=current]:h-1.5 group-data-[state=upcoming]:bg-line group-data-[state=upcoming]:group-hover:bg-line-strong forced-colors:bg-[CanvasText] forced-colors:group-data-[state=current]:bg-[Highlight] forced-colors:group-data-[state=upcoming]:border forced-colors:group-data-[state=upcoming]:bg-[Canvas]"></span></span>
                    {{-- On the narrowest screens five labels don't fit; the current step is still named underneath. --}}
                    <span
                        class="mt-1.5 hidden text-xs text-fg-muted [overflow-wrap:anywhere] group-hover:text-fg group-data-[state=current]:font-medium group-data-[state=current]:text-fg min-[23.75em]:block">{{ $s['label'] }}</span>
                </button>
            @endforeach
        </div>
        {{-- Every step shares one grid cell, so the card is always as tall as its tallest step and never jumps. --}}
        <div class="grid min-h-[200px] px-4 pb-4 pt-2">
            @foreach ($w['steps'] as $i => $s)
                <div @class(['min-w-0 [grid-area:1/1]', 'invisible' => $i > 0]) data-step>
                    <p class="text-sm"><span class="font-mono text-xs text-fg-subtle">Step {{ $i + 1 }} of {{ $n }}</span> <span
                            class="font-medium">{{ $s['tab'] }}</span>
                        @isset($s['who'])
                            <span class="ml-2 rounded-full bg-subtle px-2 py-0.5 text-xs text-fg-muted">{{ $s['who'] }}</span>
                        @endisset
                    </p>
                    <p class="mt-1.5 text-sm text-fg-muted" data-lead>{{ $s['lead'] }}</p>
                    @isset($s['terminal'])
                        <pre class="mt-3 overflow-x-auto rounded-control bg-[#17171c] p-3 font-mono text-xs leading-relaxed text-[#e4e4e8]">{{ $s['terminal'] }}</pre>
                    @else
                        <ul class="mt-3 divide-y divide-line rounded-control border border-line">
                            @foreach ($s['rows'] as $row)
                                <li class="flex items-center gap-3 px-3 py-2 text-[13px]">
                                    <span class="box-border h-2 w-2 shrink-0 rounded-full {{ $tone[$row[0]][0] }}" aria-hidden="true"></span>
                                    <span class="w-20 shrink-0 font-medium sm:w-28">{{ $row[1] }}</span>
                                    <span class="min-w-0 flex-1 truncate font-mono text-xs text-fg-muted">{{ $row[2] }}</span>
                                    @isset($row[3])
                                        <span class="shrink-0 text-xs {{ $tone[$row[0]][1] }}">{{ $row[3] }}</span>
                                    @endisset
                                </li>
                            @endforeach
                        </ul>
                    @endisset
                </div>
            @endforeach
        </div>
        <div class="flex items-center gap-2 border-t border-line px-4 py-3">
            <x-lifna::button type="button" variant="ghost" class="-ml-2 [@media(pointer:coarse)]:min-h-11 [@media(pointer:coarse)]:min-w-11" aria-label="Pause walkthrough" data-play>
                <iconify-icon icon="lucide:pause" class="text-base" aria-hidden="true" data-play-icon></iconify-icon>
                <span class="hidden min-[23.75em]:inline" data-play-label>Pause</span>
            </x-lifna::button>
            {{-- aria-disabled, not disabled: going back to the first step must not drop keyboard focus. --}}
            <x-lifna::button type="button" variant="secondary" class="ml-auto [@media(pointer:coarse)]:min-h-11" aria-disabled="true" data-previous>Previous</x-lifna::button>
            <x-lifna::button type="button" class="min-w-[5.5rem] min-[23.75em]:min-w-[6.75rem] [@media(pointer:coarse)]:min-h-11" data-next>
                <span data-next-label>Next step</span>
                <iconify-icon icon="lucide:arrow-right" class="-mr-0.5 hidden text-base min-[23.75em]:inline-block" aria-hidden="true" data-next-icon></iconify-icon>
            </x-lifna::button>
        </div>
        {{-- Steps chosen by hand are announced here. Autoplay stays silent, so it never talks over a screen reader. --}}
        <p class="sr-only" role="status" data-announce></p>
    </div>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-x-4 gap-y-2 sm:flex-nowrap text-xs text-fg-subtle">
        <details class="min-w-0">
            <summary class="cursor-pointer">Read the walkthrough as text</summary>
            <ol class="mt-2 list-decimal space-y-1 pl-5">
                @foreach ($w['steps'] as $s)
                    <li>{{ $s['tab'] }}{{ isset($s['who']) ? ' (' . $s['who'] . ')' : '' }}: {{ $s['lead'] }}</li>
                @endforeach
            </ol>
        </details>
        <span class="shrink-0">Demo data · no sound</span>
    </div>
</figure>
@once
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.addEventListener('DOMContentLoaded', function() {
            var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
            var walkthroughs = new Map();
            document.querySelectorAll('[data-walkthrough]').forEach(function(root) {
                var find = function(name) {
                    return root.querySelector('[data-' + name + ']');
                };
                var steps = root.querySelectorAll('[data-step]'),
                    badges = root.querySelectorAll('[data-step-badge]'),
                    buttons = root.querySelectorAll('[data-step-button]');
                var play = find('play'),
                    previous = find('previous'),
                    next = find('next'),
                    announce = find('announce');
                var last = steps.length - 1;
                var i = 0,
                    playing = !reduced.matches,
                    pausedByVisitor = false,
                    onScreen = false,
                    timer = null;
                // Restarting the timer on every change gives each step its full time.
                var schedule = function() {
                    clearTimeout(timer);
                    if (!playing || !onScreen || document.hidden) return;
                    timer = setTimeout(function() {
                        i++;
                        playing = i < last;
                        render();
                    }, 3600);
                };
                var render = function() {
                    steps.forEach(function(s, k) {
                        s.classList.toggle('invisible', k !== i);
                    });
                    badges.forEach(function(b, k) {
                        b.hidden = k !== i;
                    });
                    buttons.forEach(function(b, k) {
                        b.dataset.state = k < i ? 'done' : k === i ? 'current' : 'upcoming';
                        if (k === i) b.setAttribute('aria-current', 'step');
                        else b.removeAttribute('aria-current');
                    });
                    play.setAttribute('aria-label', playing ? 'Pause walkthrough' : 'Play walkthrough');
                    find('play-label').textContent = playing ? 'Pause' : 'Play';
                    find('play-icon').setAttribute('icon', playing ? 'lucide:pause' : 'lucide:play');
                    previous.setAttribute('aria-disabled', String(i === 0));
                    find('next-label').textContent = i === last ? 'Replay' : 'Next step';
                    find('next-icon').setAttribute('icon', i === last ? 'lucide:rotate-ccw' : 'lucide:arrow-right');
                    schedule();
                };
                var pause = function() {
                    playing = false;
                    pausedByVisitor = true;
                };
                var say = function() {
                    announce.textContent = buttons[i].getAttribute('aria-label') + '. ' + steps[i].querySelector('[data-lead]').textContent;
                };
                var goTo = function(k) {
                    pause();
                    i = k;
                    render();
                    say();
                };
                var restart = function(autoplay) {
                    i = 0;
                    playing = autoplay;
                    pausedByVisitor = false;
                    render();
                };
                buttons.forEach(function(b, k) {
                    b.addEventListener('click', function() {
                        goTo(k);
                    });
                });
                previous.addEventListener('click', function() {
                    if (i > 0) goTo(i - 1);
                });
                next.addEventListener('click', function() {
                    if (i < last) return goTo(i + 1);
                    restart(!reduced.matches);
                    say();
                });
                play.addEventListener('click', function() {
                    if (playing) {
                        pause();
                        render();
                    } else if (i === last) {
                        restart(true);
                    } else {
                        playing = true;
                        pausedByVisitor = false;
                        render();
                    }
                });
                // Autoplay must not change the step under someone about to use a control: reaching one with the
                // keyboard pauses it, and pointing at one restarts that step's time.
                [previous, next].concat(Array.prototype.slice.call(buttons)).forEach(function(control) {
                    control.addEventListener('focus', function() {
                        if (!playing || !control.matches(':focus-visible')) return;
                        pause();
                        render();
                    });
                    control.addEventListener('pointerenter', schedule);
                    control.addEventListener('pointerdown', schedule);
                });
                reduced.addEventListener('change', function() {
                    if (!reduced.matches) return;
                    playing = false;
                    render();
                });
                document.addEventListener('visibilitychange', schedule);
                // Autoplay stops at the last step, so it must not run before the visitor has scrolled to it.
                new IntersectionObserver(function(entries) {
                    onScreen = entries[entries.length - 1].isIntersecting;
                    schedule();
                }, {
                    threshold: 0.25
                }).observe(root);
                walkthroughs.set(root, {
                    restart: function(paused) {
                        announce.textContent = '';
                        restart(!paused && !reduced.matches);
                        pausedByVisitor = paused;
                    },
                    pausedByVisitor: function() {
                        return pausedByVisitor;
                    },
                });
                render();
            });
            document.querySelectorAll('[data-walkthrough-tabs]').forEach(function(root) {
                var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
                var walkthroughOf = function(tab) {
                    return walkthroughs.get(document.getElementById(tab.getAttribute('aria-controls')).querySelector('[data-walkthrough]'));
                };
                var select = function(k) {
                    var from = tabs.findIndex(function(t) {
                        return t.getAttribute('aria-selected') === 'true';
                    });
                    tabs.forEach(function(t, j) {
                        t.setAttribute('aria-selected', String(j === k));
                        t.tabIndex = j === k ? 0 : -1;
                        document.getElementById(t.getAttribute('aria-controls')).hidden = j !== k;
                    });
                    tabs[k].focus();
                    // The other scenario starts from its first step, and stays paused if the visitor had paused.
                    if (k !== from) walkthroughOf(tabs[k]).restart(walkthroughOf(tabs[from]).pausedByVisitor());
                };
                tabs.forEach(function(t, k) {
                    t.addEventListener('click', function() {
                        select(k);
                    });
                    t.addEventListener('keydown', function(e) {
                        if (e.key === 'ArrowRight') select((k + 1) % tabs.length);
                        if (e.key === 'ArrowLeft') select((k - 1 + tabs.length) % tabs.length);
                    });
                });
            });
        });
    </script>
@endonce
