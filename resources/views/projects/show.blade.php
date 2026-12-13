<x-layouts.app :title="$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name]]" />

    <div class="grid gap-6 lg:grid-cols-2">
        <x-lifna::card title="Repositories">
            <x-lifna::empty-state
                icon="lucide:github"
                title="No repositories connected"
                description="Connecting GitHub is the next step on the roadmap. Pilot will only see the repositories you choose." />
        </x-lifna::card>

        <x-lifna::card title="Tasks">
            <x-lifna::empty-state
                icon="lucide:list-checks"
                title="No tasks yet"
                description="Once a repository is connected you'll be able to describe a change and review Pilot's plan before any code is written." />
        </x-lifna::card>
    </div>
</x-layouts.app>
