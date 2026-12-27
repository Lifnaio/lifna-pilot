@props(['message', 'organisation'])
@inject('billing', 'App\Services\Billing\Billing')

{{-- A plan limit is a next step, not a failure: owners get a way to the plans, everyone else is told who can. --}}
<x-lifna::alert tone="info" title="This needs the Team plan" icon="lucide:sparkles" {{ $attributes }}>
    {{ $message }}
    @if ($organisation && auth()->user()?->can('manageBilling', $organisation))
        <x-slot:actions>
            @if ($billing->canStartTrial($organisation))
                <x-start-trial size="sm" />
                <x-lifna::button :href="route('settings.billing')" size="sm" variant="secondary">See plans</x-lifna::button>
            @else
                <x-lifna::button :href="route('settings.billing')" size="sm" icon="lucide:credit-card">See plans</x-lifna::button>
            @endif
        </x-slot:actions>
    @elseif ($organisation)
        Ask an owner of {{ $organisation->name }} to move it to the Team plan under Billing.
    @endif
</x-lifna::alert>
