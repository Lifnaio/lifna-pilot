{{-- Stand-in for lifna-ui's provider-button (Lifnaio/lifna-ui#13), copied unchanged. Use <x-lifna::provider-button> and delete this file once a lifna-ui release includes it. --}}
@props(['provider' => 'github', 'label' => null])
@php
    [$name, $icon] = match ($provider) {
        'gitlab' => ['GitLab', 'lucide:gitlab'],
        'google' => ['Google', 'lucide:chrome'],
        default => ['GitHub', 'lucide:github'],
    };
@endphp
{{-- "Continue with GitHub": a full-width secondary button with the provider's mark. Put it in the provider's own form;
     it submits that form. --}}
<x-lifna::button variant="secondary" :icon="$icon" {{ $attributes->class(['w-full !h-10']) }} data-lifna-provider="{{ $provider }}">{{ $label ?? 'Continue with '.$name }}</x-lifna::button>
