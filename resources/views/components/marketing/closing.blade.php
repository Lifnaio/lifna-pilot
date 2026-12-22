@props(['title', 'text'])
<section class="border-t border-line bg-canvas" aria-labelledby="closing-h">
    <div class="mx-auto flex max-w-6xl flex-col gap-6 px-6 py-14 md:flex-row md:items-end md:justify-between">
        <div>
            <h2 id="closing-h" class="text-2xl font-semibold tracking-tight sm:text-[28px]">{{ $title }}</h2>
            <p class="mt-2 max-w-xl text-[15px] leading-relaxed text-fg-muted">{{ $text }}</p>
        </div>
        <div class="flex flex-wrap gap-3">{{ $actions }}</div>
    </div>
</section>
