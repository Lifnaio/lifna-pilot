<x-layouts.app title="New group">
    <x-lifna::page-header title="New group" :subtitle="$organisation->name"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => 'New group']]" />

    @if ($planLimit && ! session('plan_limit'))
        <x-plan-limit :message="$planLimit" :organisation="$organisation" class="mb-6 max-w-2xl" />
    @endif

    <x-lifna::card class="max-w-2xl">
        <form method="POST" action="{{ route('projects.store') }}" class="space-y-5">
            @csrf
            <div>
                <x-lifna::label for="name">Name</x-lifna::label>
                <x-lifna::input id="name" name="name" :value="old('name')" required autofocus maxlength="100" :invalid="$errors->has('name')" />
                <x-lifna::field-error :messages="$errors->get('name')" />
            </div>
            <div>
                <x-lifna::label for="description">Description <span class="font-normal text-fg-subtle">(optional)</span></x-lifna::label>
                <textarea id="description" name="description" rows="3" maxlength="2000"
                    @class([
                        'block w-full rounded-control text-sm shadow-surface',
                        'border-line-control focus:border-accent focus:ring-accent' => ! $errors->has('description'),
                        'border-danger-line focus:border-danger focus:ring-danger' => $errors->has('description'),
                    ])>{{ old('description') }}</textarea>
                <x-lifna::field-error :messages="$errors->get('description')" />
            </div>
            <div class="flex items-center gap-2">
                <x-lifna::button icon="lucide:plus">Create group</x-lifna::button>
                <x-lifna::button variant="ghost" :href="route('projects.index')">Cancel</x-lifna::button>
            </div>
        </form>
    </x-lifna::card>
</x-layouts.app>
