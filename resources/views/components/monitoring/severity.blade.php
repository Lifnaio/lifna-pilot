@props(['of'])
<x-lifna::badge :tone="$of->tone()" :icon="$of === \App\Enums\FindingSeverity::Critical ? 'lucide:octagon-alert' : null" {{ $attributes }}>{{ $of->label() }}</x-lifna::badge>
