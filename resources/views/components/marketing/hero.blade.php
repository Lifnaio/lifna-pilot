@props(['eyebrow', 'title', 'lead', 'note' => null])
<section class="mx-auto max-w-6xl px-6 pb-16 pt-16 sm:pt-24">
    <p class="mb-6 font-mono text-[13px] text-fg-subtle">{{ $eyebrow }}</p>
    <h1 class="max-w-4xl text-[clamp(2.25rem,5.5vw,4.25rem)] font-semibold leading-[1.04] tracking-[-0.035em]">{{ $title }}</h1>
    <p class="mt-6 max-w-[38rem] text-[17px] leading-relaxed text-fg-muted">{{ $lead }}</p>
    @isset($actions)
        <div class="mt-8 flex flex-wrap items-center gap-3">{{ $actions }}</div>
    @endisset
    @if ($note)
        <p class="mt-4 text-[13px] text-fg-subtle">{{ $note }}</p>
    @endif
    {{ $slot }}
</section>
