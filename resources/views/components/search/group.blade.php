@props(['id', 'title'])
<div role="group" aria-labelledby="{{ $id }}-title" data-command-group {{ $attributes }}>
    <p id="{{ $id }}-title" class="px-2.5 pb-1 pt-2 text-xs font-medium text-fg-muted">{{ $title }}</p>
    {{ $slot }}
</div>
