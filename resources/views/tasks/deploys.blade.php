@php($environment = $preview['environment'])
<x-layouts.app :title="'Deploy activity · '.$task->title">
    <x-lifna::page-header title="Deploy activity" :subtitle="$environment ? $preview['provider'].' · '.$environment->name : $task->title" icon="lucide:rocket"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $task->title, 'url' => route('projects.tasks.show', [$project, $task])], ['label' => 'Deploy activity']]" />

    <div class="max-w-4xl">
        @include('tasks.partials.deploy-logs')
    </div>
</x-layouts.app>
