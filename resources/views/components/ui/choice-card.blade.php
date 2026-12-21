{{-- Stand-in for lifna-ui's choice-card (Lifnaio/lifna-ui#13), copied unchanged. Use <x-lifna::choice-card> and delete this file once a lifna-ui release includes it. --}}
@props(['label', 'description' => null, 'icon' => null, 'name', 'value', 'checked' => false, 'id' => null])
{{-- A radio as a card, for a choice that needs a line of explanation. Selected is an ink border and a filled radio,
     never a coloured fill or ring; the accent appears only as the keyboard focus outline. Group several in a
     fieldset with a legend. --}}
<label @if ($id) for="{{ $id }}" @endif {{ $attributes->class([
    'relative flex cursor-pointer items-start gap-2.5 rounded-control border border-line-control bg-surface px-3 py-2.5 transition-colors hover:border-fg-subtle',
    'has-[:checked]:border-fg',
    'has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-accent',
]) }} data-lifna-choice-card>
    <input type="radio" @if ($id) id="{{ $id }}" @endif name="{{ $name }}" value="{{ $value }}" @checked($checked) class="mt-0.5 h-4 w-4 flex-shrink-0 border-line-control text-fg focus:ring-0 focus:ring-offset-0">
    <span class="min-w-0">
        <span class="flex items-center gap-1.5 text-sm font-medium text-fg">@if ($icon)<iconify-icon icon="{{ $icon }}" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>@endif{{ $label }}</span>
        @if ($description)<span class="mt-0.5 block text-xs text-fg-muted">{{ $description }}</span>@endif
    </span>
</label>
