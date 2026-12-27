{{-- Shown only where Billing::canStartTrial() allows it. The server checks again. --}}
<form method="POST" action="{{ route('settings.billing.trial') }}" data-start-trial>
    @csrf
    <x-lifna::button {{ $attributes }}>Start {{ config('pilot.billing.trial_days') }} day free trial</x-lifna::button>
</form>
