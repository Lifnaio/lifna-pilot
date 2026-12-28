{{-- The quick actions of one row. Those that need an answer first (snooze, dismiss, ticket) open the finding itself. --}}
@props(['finding', 'actions'])
@php
    $quick = array_values(array_intersect(['task', 'investigate', 'acknowledge', 'recheck', 'reopen'], $actions));
    $labels = ['task' => ['Create task', 'lucide:sparkles'], 'investigate' => ['Investigate with Pilot', 'lucide:search-code'], 'acknowledge' => ['Acknowledge', 'lucide:check'], 'recheck' => ['Check again', 'lucide:refresh-cw'], 'reopen' => ['Open again', 'lucide:undo-2']];
@endphp
<x-lifna::dropdown :id="'finding-'.$finding->key" icon="lucide:ellipsis" :ariaLabel="'Actions for '.$finding->title" align="right" variant="ghost" size="sm">
    <x-lifna::dropdown-item :href="$finding->url()" icon="lucide:arrow-right">Open finding</x-lifna::dropdown-item>
    @if ($finding->task)
        <x-lifna::dropdown-item :href="route('projects.tasks.show', [$finding->task->project_id, $finding->task])" icon="lucide:circle-dot">Open task</x-lifna::dropdown-item>
    @endif
    @if ($quick)<x-lifna::dropdown-separator />@endif
    @foreach ($quick as $action)
        <x-lifna::dropdown-item :icon="$labels[$action][1]" :data-submits="'act-'.$finding->key.'-'.$action">{{ $labels[$action][0] }}</x-lifna::dropdown-item>
    @endforeach
    @if (array_intersect(['snooze', 'dismiss'], $actions))
        <x-lifna::dropdown-item :href="$finding->url().'#decide'" icon="lucide:bell-off">Snooze or dismiss</x-lifna::dropdown-item>
    @endif
</x-lifna::dropdown>
@foreach ($quick as $action)
    <form id="act-{{ $finding->key }}-{{ $action }}" method="POST" action="{{ route('monitoring.findings.act', [$finding->key, $action]) }}" class="hidden">@csrf</form>
@endforeach
