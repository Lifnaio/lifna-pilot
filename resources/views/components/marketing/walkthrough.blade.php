@props(['w', 'flat' => false])
@php
    // A short walkthrough with demo data: steps advance every 3.6 s, choosing a step pauses it, and reduced
    // motion turns autoplay off. The steps are also listed as text underneath.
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
        <div class="flex gap-1 px-4 pt-3" role="group" aria-label="Steps">
            @foreach ($w['steps'] as $i => $s)
                <button type="button" class="flex-1 py-1.5" aria-label="Step {{ $i + 1 }}: {{ $s['tab'] }}"
                    @if ($i === 0) aria-current="step" @endif data-step-button><span @class([
                        'block h-[3px] rounded-full',
                        'bg-accent' => $i === 0,
                        'bg-line' => $i > 0,
                    ])
                        data-step-bar></span></button>
            @endforeach
        </div>
        <div class="min-h-[200px] px-4 pb-4 pt-2" aria-live="polite">
            @foreach ($w['steps'] as $i => $s)
                <div data-step @if ($i) hidden @endif>
                    <p class="text-sm"><span class="font-mono text-xs text-fg-subtle">Step {{ $i + 1 }} of {{ $n }}</span> <span
                            class="font-medium">{{ $s['tab'] }}</span>
                        @isset($s['who'])
                            <span class="ml-2 rounded-full bg-subtle px-2 py-0.5 text-xs text-fg-muted">{{ $s['who'] }}</span>
                        @endisset
                    </p>
                    <p class="mt-1.5 text-sm text-fg-muted">{{ $s['lead'] }}</p>
                    @isset($s['terminal'])
                        <pre class="mt-3 overflow-x-auto rounded-control bg-[#17171c] p-3 font-mono text-xs leading-relaxed text-[#e4e4e8]">{{ $s['terminal'] }}</pre>
                    @else
                        <ul class="mt-3 divide-y divide-line rounded-control border border-line">
                            @foreach ($s['rows'] as $row)
                                <li class="flex items-center gap-3 px-3 py-2 text-[13px]">
                                    <span class="box-border h-2 w-2 shrink-0 rounded-full {{ $tone[$row[0]][0] }}" aria-hidden="true"></span>
                                    <span class="w-28 shrink-0 font-medium">{{ $row[1] }}</span>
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
        <div class="flex items-center justify-between border-t border-line px-4 py-2 text-xs text-fg-subtle">
            <button type="button" class="inline-flex items-center gap-1.5 rounded px-1 py-0.5 text-fg-muted hover:text-fg" data-play aria-pressed="false"><span
                    aria-hidden="true" data-play-glyph>❚❚</span><span data-play-label>Pause</span></button>
            <span>Demo data · no sound</span>
        </div>
    </div>
    <details class="mt-2 text-xs text-fg-subtle">
        <summary class="cursor-pointer">Read the walkthrough as text</summary>
        <ol class="mt-2 list-decimal space-y-1 pl-5">
            @foreach ($w['steps'] as $s)
                <li>{{ $s['tab'] }}{{ isset($s['who']) ? ' (' . $s['who'] . ')' : '' }}: {{ $s['lead'] }}</li>
            @endforeach
        </ol>
    </details>
</figure>
@once
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.addEventListener('DOMContentLoaded', function() {
            var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
            document.querySelectorAll('[data-walkthrough]').forEach(function(root) {
                var steps = root.querySelectorAll('[data-step]'),
                    badges = root.querySelectorAll('[data-step-badge]'),
                    buttons = root.querySelectorAll('[data-step-button]');
                var play = root.querySelector('[data-play]'),
                    glyph = root.querySelector('[data-play-glyph]'),
                    label = root.querySelector('[data-play-label]');
                var i = 0,
                    paused = reduced.matches;
                var show = function(next) {
                    i = next;
                    steps.forEach(function(s, k) {
                        s.hidden = k !== i;
                    });
                    badges.forEach(function(b, k) {
                        b.hidden = k !== i;
                    });
                    buttons.forEach(function(b, k) {
                        if (k === i) b.setAttribute('aria-current', 'step');
                        else b.removeAttribute('aria-current');
                        var bar = b.querySelector('[data-step-bar]');
                        bar.classList.toggle('bg-accent', k <= i);
                        bar.classList.toggle('bg-line', k > i);
                    });
                };
                var render = function() {
                    play.setAttribute('aria-pressed', String(paused));
                    glyph.textContent = paused ? '▶' : '❚❚';
                    label.textContent = paused ? 'Play' : 'Pause';
                };
                buttons.forEach(function(b, k) {
                    b.addEventListener('click', function() {
                        paused = true;
                        render();
                        show(k);
                    });
                });
                play.addEventListener('click', function() {
                    paused = !paused;
                    render();
                });
                render();
                setInterval(function() {
                    if (paused || document.hidden || root.closest('[hidden]')) return;
                    show((i + 1) % steps.length);
                }, 3600);
            });
            document.querySelectorAll('[data-walkthrough-tabs]').forEach(function(root) {
                var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
                var select = function(k) {
                    tabs.forEach(function(t, j) {
                        t.setAttribute('aria-selected', String(j === k));
                        t.tabIndex = j === k ? 0 : -1;
                        document.getElementById(t.getAttribute('aria-controls')).hidden = j !== k;
                    });
                    tabs[k].focus();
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
