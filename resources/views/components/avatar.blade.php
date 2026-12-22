@props(['user' => null, 'initial' => null])

@php
    $photo = $user?->avatarUrl(96);
    // Two initials, as designed: first and last name, or the first two letters of a single name.
    $words = preg_split('/\s+/u', trim((string) ($user?->name ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    $letters = count($words) > 1 ? mb_substr($words[0], 0, 1).mb_substr(end($words), 0, 1) : mb_substr($words[0] ?? '?', 0, 2);
@endphp

{{-- The initial sits under the photo, so it still shows while the photo loads or if GitHub can't be reached. --}}
<span {{ $attributes->class(['relative flex flex-shrink-0 items-center justify-center overflow-hidden']) }} @if ($photo) data-avatar-photo @endif>
    {{ $initial ?? mb_strtoupper($letters) }}
    @if ($photo)
        <img src="{{ $photo }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="absolute inset-0 h-full w-full object-cover">
    @endif
</span>
