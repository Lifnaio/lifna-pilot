@props(['status'])
@php
    // Every feature claim on the marketing pages carries one of these labels.
    $s = [
        'available' => ['Available', 'bg-success', 'text-success-fg'],
        'early' => ['Early access', 'border-2 border-accent', 'text-accent-fg'],
        'development' => ['In development', 'border-2 border-warning', 'text-warning-fg'],
        'planned' => ['Planned', 'border-[1.5px] border-dashed border-fg-subtle', 'text-fg-muted'],
        'proposed' => ['Proposed', 'border-[1.5px] border-dashed border-fg-subtle', 'text-fg-muted'],
        'not-offered' => ['Not offered', 'border border-line-strong', 'text-fg-subtle'],
    ][$status];
@endphp
<span {{ $attributes->class(['inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap text-xs font-medium', $s[2]]) }}
    data-status="{{ $status }}"><span class="box-border h-2 w-2 rounded-full {{ $s[1] }}" aria-hidden="true"></span>{{ $s[0] }}</span>
