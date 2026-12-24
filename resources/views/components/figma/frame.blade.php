@props(['project', 'task', 'design', 'snapshot', 'label' => null, 'fit' => 'h-full w-full object-cover object-top', 'removable' => false])
{{-- One saved copy of a design. It opens in the design viewer; without scripts it is a link to the picture. --}}
@php($url = route('projects.tasks.designs.image', [$project, $task, $design, $snapshot]))
<a href="{{ $url }}" data-design-view data-design="{{ $design->id }}" data-name="{{ $design->label() }}" data-figma="{{ $design->url() }}" data-width="{{ $snapshot->width }}"
    data-about="{{ collect([$label, $design->file_name, $snapshot->width.' × '.$snapshot->height, 'saved from Figma '.$snapshot->created_at->diffForHumans()])->filter()->join(' · ') }}"
    @if ($removable) data-remove="{{ route('projects.tasks.designs.destroy', [$project, $task, $design]) }}" @endif
    {{ $attributes->merge(['class' => 'block overflow-hidden rounded-control border border-line bg-subtle hover:border-line-strong']) }}>
    <img src="{{ $url }}" alt="Open {{ $design->label() }}{{ $label ? ', '.lcfirst($label) : '' }}" loading="lazy" class="{{ $fit }}">
</a>
