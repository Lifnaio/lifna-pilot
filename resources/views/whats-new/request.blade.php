<x-layouts.app title="Request a feature" width="max-w-3xl">
    <x-lifna::page-header title="Request a feature" subtitle="Check the list first: if it is already there, vote for it instead."
        :breadcrumbs="[['label' => 'What\'s new', 'url' => route('whats-new')], ['label' => 'Request a feature']]" />

    <x-lifna::card :level="2">
        <form method="POST" action="{{ route('whats-new.request.store') }}" class="space-y-5">
            @csrf
            <div>
                <x-lifna::label for="title">What would you like?</x-lifna::label>
                <x-lifna::input id="title" name="title" :value="old('title')" required maxlength="150" :invalid="$errors->has('title')" />
                <x-lifna::field-error :messages="$errors->get('title')" />
            </div>
            <div>
                <x-lifna::label for="body">How would it help?</x-lifna::label>
                <x-lifna::textarea id="body" name="body" rows="7" required maxlength="5000" placeholder="What are you trying to do, and what do you do today?" :error="$errors->get('body')">{{ old('body') }}</x-lifna::textarea>
                <p class="mt-1 text-xs text-fg-muted">A person reads this first. If it is added, a checked version goes on GitHub, where anyone may be able to read it, without your name. Please leave out client names, passwords and keys.</p>
            </div>
            <x-lifna::button icon="lucide:send">Send request</x-lifna::button>
        </form>
    </x-lifna::card>
</x-layouts.app>
