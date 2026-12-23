{{-- A dot and a word. Works for a check's state and a finding's status; both give a label and a tone. --}}
@props(['of', 'label' => null, 'tone' => null])
<span {{ $attributes->class(['inline-flex items-center gap-1.5 text-sm text-fg']) }}><span aria-hidden="true" class="inline-flex flex-shrink-0"><x-lifna::status-dot :tone="$tone ?? $of->tone()" size="sm" :pulse="false" /></span><span>{{ $label ?? $of->label() }}</span></span>
