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
@if (session('error') && session('plan_limit'))
    <x-plan-limit :message="session('error')" :organisation="$currentOrganisation" :class="$class" />
@elseif (session('error'))
    <x-lifna::alert tone="danger" :class="$class">{{ session('error') }}</x-lifna::alert>
@endif
