@if (session('status'))
    <x-lifna::alert tone="success" :class="$class">{{ session('status') }}</x-lifna::alert>
@endif
@if (session('warning'))
    <x-lifna::alert tone="warning" :class="$class">
        {{ session('warning') }}
        @if (session('warning_link'))
            <a href="{{ session('warning_link')['url'] }}" class="font-medium text-accent-fg underline">{{ session('warning_link')['label'] }}</a>
        @endif
    </x-lifna::alert>
@endif
@if (auth()->user() && ! auth()->user()->hasVerifiedEmail())
    <x-lifna::alert tone="info" icon="lucide:mail" title="Confirm your email" :class="$class" data-verify-email>
        Open the link we sent to {{ auth()->user()->email }}. Until then you can look around, but not connect GitHub, Jira, GitLab, an AI key, hosting or logs.
        <x-slot:actions>
            <form method="POST" action="{{ route('verification.send') }}">
                @csrf
                <x-lifna::button size="sm" variant="secondary">Send the link again</x-lifna::button>
            </form>
        </x-slot:actions>
    </x-lifna::alert>
@endif
{{-- Stays on every page until an owner picks a plan. Back from checkout, the page says the payment is being confirmed instead. --}}
@if (($choosePlan ?? false) && request()->query('checkout') !== 'done')
    @php($onBilling = request()->routeIs('settings.billing'))
    @php($trialEnds = $currentOrganisation->trial_ends_at?->format('j F Y'))
    <x-lifna::alert tone="info" icon="lucide:credit-card" :title="$onTrial ? 'Team plan trial' : 'Choose a plan'" :class="$class" data-choose-plan>
        @if ($onTrial)
            {{ $currentOrganisation->name }} has the Team plan free until {{ $trialEnds }}. Choose what happens after that{{ $onBilling ? ' below' : '' }}.
        @elseif ($trialEnds)
            {{ $currentOrganisation->name }}'s trial ended on {{ $trialEnds }}. {{ $onBilling ? 'Stay on Starter for free, or choose the Team plan below.' : 'Stay on Starter for free, or move to the Team plan.' }}
        @elseif ($startTrial)
            {{ $currentOrganisation->name }} hasn't chosen a plan yet. {{ $onBilling ? 'Stay on Starter for free, try the Team plan, or choose it below.' : 'Stay on Starter for free, or try the Team plan with no card.' }}
        @else
            {{ $currentOrganisation->name }} hasn't chosen a plan yet. {{ $onBilling ? 'Stay on Starter for free, or choose the Team plan below.' : 'Stay on Starter for free, or move to the Team plan.' }}
        @endif
        @unless ($onBilling)
            <x-slot:actions>
                @if ($startTrial)
                    <x-start-trial size="sm" />
                @endif
                <x-lifna::button :href="route('settings.billing')" size="sm" variant="secondary">See plans</x-lifna::button>
            </x-slot:actions>
        @endunless
    </x-lifna::alert>
@endif
@if (session('error') && session('plan_limit'))
    <x-plan-limit :message="session('error')" :organisation="$currentOrganisation" :class="$class" />
@elseif (session('error'))
    <x-lifna::alert tone="danger" :class="$class">{{ session('error') }}</x-lifna::alert>
@endif
