@props(['user' => null, 'initial' => null])

@php($photo = $user?->avatarUrl(96))

{{-- The initial sits under the photo, so it still shows while the photo loads or if GitHub can't be reached. --}}
<span {{ $attributes->class(['relative flex flex-shrink-0 items-center justify-center overflow-hidden']) }} @if ($photo) data-avatar-photo @endif>
    {{ $initial ?? mb_strtoupper(mb_substr($user?->name ?? '?', 0, 1)) }}
    @if ($photo)
        <img src="{{ $photo }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="absolute inset-0 h-full w-full object-cover">
    @endif
</span>
