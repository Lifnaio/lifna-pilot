@props(['title'])
{{-- One of the four groups in Task details: its cards share a border and are split by hairlines. A group with nothing to
     show leaves no heading behind. --}}
@if (trim(preg_replace('/<!--.*?-->/s', '', $slot->toHtml())) !== '')
    <section {{ $attributes }} aria-label="{{ $title }}" data-details-group="{{ \Illuminate\Support\Str::slug($title) }}">
        <h3 class="mb-1.5 px-1 text-xs font-medium text-fg-muted">{{ $title }}</h3>
        <div class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">{{ $slot }}</div>
    </section>
@endif
