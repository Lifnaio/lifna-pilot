@props(['title'])
{{-- One card in Task details, as designed: a title row with an optional verdict on the right, then the body. Neutral
     always; colour only marks the verdict. --}}
<section {{ $attributes->merge(['class' => 'overflow-hidden rounded-card border border-line bg-surface shadow-surface']) }}>
    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-line px-3.5 py-2.5">
        <h3 class="text-sm font-semibold text-fg">{{ $title }}</h3>
        {{ $verdict ?? '' }}
    </div>
    {{ $slot }}
</section>
