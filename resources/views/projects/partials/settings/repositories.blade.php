<section id="repositories" class="scroll-mt-6 space-y-4" aria-labelledby="repositories-heading">
    <div>
        <h2 id="repositories-heading" class="text-base font-semibold text-slate-900">Branches and workflow</h2>
        <p class="mt-1 text-sm text-slate-600">
            How Pilot names branches and opens pull requests in each repository, and which workflow it follows.
            Workflows themselves are in <a href="{{ route('settings.workflows') }}" class="font-medium text-purple-700 hover:underline">Workflow settings</a>.
        </p>
    </div>

    <x-lifna::card padding="p-0" data-repository-settings>
        @foreach ($repositories as $repository)
            <div class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0">
                <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-slate-500"></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-slate-800">{{ $repository->full_name }}</p>
                    <p class="text-xs text-slate-500">
                        Into {{ $repository->pullRequestBase() }} · {{ $repository->open_as_draft ? 'draft' : 'ready for review' }} · {{ $repository->workflow?->name ?? $defaultWorkflow->name.' (team default)' }} workflow
                    </p>
                </div>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:settings-2" :href="route('projects.repositories.settings', [$project, $repository])">Edit</x-lifna::button>
            </div>
        @endforeach
    </x-lifna::card>
</section>
