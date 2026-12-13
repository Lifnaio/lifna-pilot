<x-layouts.app title="New team">
    <x-lifna::page-header title="New team" subtitle="A shared workspace for an agency, company or group." icon="lucide:building-2" />

    <x-lifna::card class="max-w-2xl">
        <form method="POST" action="{{ route('teams.store') }}" class="space-y-5">
            @csrf
            <div>
                <x-lifna::label for="name">Team name</x-lifna::label>
                <x-lifna::input id="name" name="name" :value="old('name')" required autofocus maxlength="100" placeholder="Acme Agency" :invalid="$errors->has('name')" />
                <x-lifna::field-error :messages="$errors->get('name')" />
                <p class="mt-1 text-xs text-slate-500">You'll be the owner. Projects, GitHub, Jira and the Claude key are set up per team, and your personal workspace stays as it is.</p>
            </div>
            <div class="flex items-center gap-2">
                <x-lifna::button icon="lucide:plus">Create team</x-lifna::button>
                <x-lifna::button variant="ghost" :href="route('dashboard')">Cancel</x-lifna::button>
            </div>
        </form>
    </x-lifna::card>
</x-layouts.app>
