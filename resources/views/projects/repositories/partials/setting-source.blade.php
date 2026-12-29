{{-- Whose value is in force for one setting, and how to go back to the default. Needs $own (RepositorySetup::own) and $setting. --}}
<span class="flex items-center gap-2 text-xs text-fg-muted" data-setting-source="{{ $setting }}">
    @if ($own[$setting]['own'])
        <x-lifna::badge>Own setting</x-lifna::badge>
        <button type="submit" form="restore-{{ $setting }}" class="rounded-control font-medium text-accent-fg hover:text-fg hover:underline [@media(pointer:coarse)]:min-h-11">Use the default<span class="sr-only"> for {{ lcfirst($own[$setting]['label']) }}</span></button>
    @else
        {{ $own[$setting]['source'] }}
    @endif
</span>
