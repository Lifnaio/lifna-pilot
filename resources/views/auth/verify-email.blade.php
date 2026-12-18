<x-layouts.guest title="Confirm your email">
    <x-lifna::card>
        <h1 class="text-xl font-semibold text-slate-900">Confirm your email</h1>
        <p class="mt-1 text-sm text-slate-500">
            We sent a link to <span class="font-medium text-slate-700">{{ auth()->user()->email }}</span>.
            Open it to confirm the address, then you can connect GitHub, Jira, GitLab, an AI key, hosting and logs.
        </p>

        @if (session('status'))
            <x-lifna::alert tone="success" class="mt-4">{{ session('status') }}</x-lifna::alert>
        @endif

        <form method="POST" action="{{ route('verification.send') }}" class="mt-6">
            @csrf
            <x-lifna::button class="w-full" icon="lucide:mail">Send the link again</x-lifna::button>
        </form>
    </x-lifna::card>

    <p class="mt-6 text-center text-sm text-slate-600">
        Wrong address? <a href="{{ route('settings.account') }}" class="font-medium text-purple-700 hover:text-purple-800">Change it under Your account</a>
        · <a href="{{ route('dashboard') }}" class="font-medium text-purple-700 hover:text-purple-800">Back to Pilot</a>
    </p>
</x-layouts.guest>
