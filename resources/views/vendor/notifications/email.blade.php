{{-- blade-formatter-disable --}}
<x-mail::message>
@if (! empty($greeting))
# {{ $greeting }}
@else
# {{ $level === 'error' ? 'Something needs your attention' : 'Hi,' }}
@endif

@foreach ($introLines as $line)
{{ $line }}

@endforeach

@isset($actionText)
<?php
$color = match ($level) {
    'success', 'error' => $level,
    default => 'primary',
};
?>
<x-mail::button :url="$actionUrl" :color="$color">
{{ $actionText }}
</x-mail::button>
@endisset

@foreach ($outroLines as $line)
{{ $line }}

@endforeach

@if (! empty($salutation))
{{ $salutation }}
@else
Thanks,<br>
The Pilot team
@endif

@isset($actionText)
<x-slot:subcopy>
If the "{{ $actionText }}" button doesn't work, copy this link into your browser:
<span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
@endisset
</x-mail::message>
