@props(['project', 'task', 'design', 'snapshot', 'label' => null, 'fit' => 'h-full w-full object-cover object-top', 'removable' => false])
{{-- One saved copy of a design. It opens in the design viewer; without scripts it is a link to the picture. --}}
@php($url = route('projects.tasks.designs.image', [$project, $task, $design, $snapshot]))
<a href="{{ $url }}" data-design-view data-design="{{ $design->id }}" data-name="{{ $design->label() }}" data-figma="{{ $design->url() }}" data-width="{{ $snapshot->width }}"
    data-about="{{ collect([$label, $design->file_name, $snapshot->width.' × '.$snapshot->height, 'saved from Figma '.$snapshot->created_at->diffForHumans()])->filter()->join(' · ') }}"
    @if ($removable) data-remove="{{ route('projects.tasks.designs.destroy', [$project, $task, $design]) }}" @endif
    {{ $attributes->merge(['class' => 'block overflow-hidden rounded-control border border-line bg-subtle hover:border-line-strong']) }}>
    <img src="{{ $url }}" alt="Open {{ $design->label() }}{{ $label ? ', '.lcfirst($label) : '' }}" loading="lazy" class="{{ $fit }}" data-design-thumb>
    {{-- designs.js swaps this in when the saved file is gone. Another version's picture is never shown in its place. --}}
    <span class="flex h-full min-h-12 w-full flex-col items-center justify-center gap-1 p-2 text-center text-xs leading-4 text-fg-muted" data-design-missing hidden>
        <iconify-icon icon="lucide:image-off" class="text-base" aria-hidden="true"></iconify-icon>
        <span @class(['sr-only' => ! $label])>{{ $label ? 'Saved picture not available' : 'Saved picture of '.$design->label().' not available' }}</span>
    </span>
</a>
