@php
    $retry = (int) (($exception ?? null)?->getHeaders()['Retry-After'] ?? 0);
    $wait = $retry > 90 ? 'about '.ceil($retry / 60).' minutes' : ($retry > 0 ? $retry.' seconds' : 'a minute');
@endphp
<x-error-page code="429" icon="lucide:hourglass" title="Too many attempts"
    :description="'To protect accounts, Pilot slows things down after several tries in a row. Wait '.$wait.', then try again.'">
    <x-slot:actions>
        <x-lifna::button :href="url('/login')" size="sm">Back to sign in</x-lifna::button>
    </x-slot:actions>
</x-error-page>
