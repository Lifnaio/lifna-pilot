@php
    $drafts = $repositories->filter(fn ($r) => $r->open_as_draft)->count();
    $reposSummary = $repositories->count().' '.\Illuminate\Support\Str::plural('repository', $repositories->count()).' · '.($drafts === 0 ? 'pull requests open ready for review' : $drafts.' open pull requests as drafts');
@endphp
<x-ui.disclosure id="repositories" :level="2" :framed="false" title="Branches and workflow" :summary="$reposSummary" :open="false" data-defaults-section="repositories">
    <div class="space-y-4 bg-canvas/60 px-4 py-4 sm:px-5">
        <p class="text-sm text-fg-muted">
            How Pilot names branches and opens pull requests in each repository, and which workflow it follows.
            Workflows themselves are in <a href="{{ route('settings.workflows') }}" class="font-medium text-accent-fg hover:underline">Workflow settings</a>.
        </p>

    <x-lifna::card padding="p-0" data-repository-settings>
        @foreach ($repositories as $repository)
            <div class="flex items-center gap-3 border-t border-line px-5 py-3 first:border-t-0">
                <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-fg-muted"></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-fg">{{ $repository->full_name }}</p>
                    <p class="text-xs text-fg-muted">
                        Into {{ $repository->pullRequestBase() }} · {{ $repository->open_as_draft ? 'draft' : 'ready for review' }} · {{ $repository->workflow?->name ?? $defaultWorkflow->name.' (team default)' }} workflow
                    </p>
                </div>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:settings-2" :href="route('projects.repositories.settings', [$project, $repository])">Edit</x-lifna::button>
            </div>
        @endforeach
    </x-lifna::card>
    </div>
</x-ui.disclosure>
