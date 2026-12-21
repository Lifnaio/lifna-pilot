{{-- Stand-in for lifna-ui's divider (Lifnaio/lifna-ui#13), copied unchanged. Use <x-lifna::divider> and delete this file once a lifna-ui release includes it. --}}
@props(['label' => null])
{{-- A rule with an optional word in the middle ("or"). Decorative, so hidden from screen readers: the controls on
     either side already say what they do. --}}
<div {{ $attributes->class(['flex items-center gap-3 text-xs text-fg-subtle']) }} aria-hidden="true" data-lifna-divider>
    <span class="h-px flex-1 bg-line"></span>@if ($label)<span>{{ $label }}</span><span class="h-px flex-1 bg-line"></span>@endif
</div>
