<x-layouts.app :title="'Settings · '.$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'Settings']]" />

    @include('projects.partials.tabs', ['current' => 'settings'])

    <x-lifna::card class="max-w-2xl" tone="danger" title="Delete project"
        subtitle="Removes this project for everyone in the team.">
        <div class="space-y-3 text-sm text-slate-600">
            <p>
                Its {{ trans_choice('{0} tasks|{1} :count task|[2,*] :count tasks', $taskCount, ['count' => $taskCount]) }}
                and {{ trans_choice('{0} repositories|{1} :count repository|[2,*] :count repositories', $repositoryCount, ['count' => $repositoryCount]) }}
                go with it, and Pilot stops picking up Jira tickets, planning ahead and following up on pull requests here.
            </p>
            <p>
                Nothing changes on GitHub, GitLab, Jira or your hosting: open pull requests, branches, tickets and previews stay where they are.
                Pilot keeps a copy for the site operator, so ask them if you delete a project by mistake.
            </p>
        </div>

        <form method="POST" action="{{ route('projects.destroy', $project) }}" class="mt-5 space-y-3">
            @csrf
            @method('DELETE')
            <div>
                <x-lifna::label for="confirm_name">Type <span class="font-semibold text-slate-900">{{ $project->name }}</span> to confirm</x-lifna::label>
                <x-lifna::input id="confirm_name" name="confirm_name" required autocomplete="off" maxlength="100" :invalid="$errors->has('confirm_name')" />
                <x-lifna::field-error :messages="$errors->get('confirm_name')" />
            </div>
            <x-lifna::button variant="danger" icon="lucide:trash-2">Delete project</x-lifna::button>
        </form>
    </x-lifna::card>
</x-layouts.app>
