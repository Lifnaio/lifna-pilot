<x-layouts.app title="New task">
    <x-lifna::page-header title="New task" :subtitle="$project->name"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'New task']]" />

    @unless ($hasKey)
        <x-lifna::alert tone="warning" class="mb-6 max-w-3xl" title="The agent can't reply yet">
            Add a Claude API key under AI providers first. You can still create the task now.
        </x-lifna::alert>
    @endunless

    <x-lifna::card class="max-w-3xl">
        <form method="POST" action="{{ route('projects.tasks.store', $project) }}" class="space-y-5">
            @csrf
            <div>
                <x-lifna::label for="description">What needs doing?</x-lifna::label>
                <textarea id="description" name="description" rows="7" required maxlength="20000" autofocus
                    placeholder="Describe the change, the bug or the question. The agent will ask about anything that's unclear before it plans."
                    @class([
                        'block w-full rounded-lg text-sm shadow-sm',
                        'border-slate-300 focus:border-purple-700 focus:ring-purple-700' => ! $errors->has('description'),
                        'border-red-300 focus:border-red-600 focus:ring-red-600' => $errors->has('description'),
                    ])>{{ old('description') }}</textarea>
                <x-lifna::field-error :messages="$errors->get('description')" />
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <x-lifna::label for="title">Title <span class="font-normal text-slate-400">(optional)</span></x-lifna::label>
                    <x-lifna::input id="title" name="title" :value="old('title')" maxlength="200" placeholder="Pilot will name it for you" :invalid="$errors->has('title')" />
                    <x-lifna::field-error :messages="$errors->get('title')" />
                </div>
                <div>
                    <x-lifna::label for="repository_id">Repository</x-lifna::label>
                    <select id="repository_id" name="repository_id" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        @forelse ($repositories as $repository)
                            <option value="{{ $repository->id }}" @selected((string) old('repository_id') === (string) $repository->id)>{{ $repository->full_name }}</option>
                        @empty
                            <option value="">No repository connected</option>
                        @endforelse
                    </select>
                    <x-lifna::field-error :messages="$errors->get('repository_id')" />
                </div>
            </div>
            <div class="flex items-center gap-2">
                <x-lifna::button icon="lucide:sparkles">Start task</x-lifna::button>
                <x-lifna::button variant="ghost" :href="route('projects.show', $project)">Cancel</x-lifna::button>
                @if ($repositories->isNotEmpty())
                    <a href="{{ route('projects.issues.index', $project) }}" class="ml-auto inline-flex items-center gap-1.5 text-sm font-medium text-purple-700 hover:underline">
                        <iconify-icon icon="lucide:github"></iconify-icon> Import a GitHub issue instead
                    </a>
                    @if ($project->organisation->hasJiraSite())
                        <a href="{{ route('projects.jira.index', $project) }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-purple-700 hover:underline">
                            <iconify-icon icon="lucide:ticket"></iconify-icon> Import from Jira
                        </a>
                    @endif
                @endif
            </div>
        </form>
    </x-lifna::card>
</x-layouts.app>
