@php
    $keys = $project->jiraLinks->pluck('jira_project_key');
    $summary = ! $organisation->hasJiraSite() ? 'Not connected' : ($keys->isEmpty() ? 'No Jira projects connected'
        : ($keys->count() <= 3 ? $keys->join(', ', ' and ') : $keys->count().' Jira projects').($jiraPaused ? ' · automatic pick-up is paused' : ''));
@endphp
<x-lifna::disclosure id="jira" :level="2" :framed="false" title="Jira" :summary="$summary" data-defaults-section="jira">
    <div class="flex flex-wrap items-center justify-between gap-3 bg-canvas/60 px-4 py-4 sm:px-5">
        <p class="min-w-0 flex-1 basis-64 text-sm text-fg-muted">Which Jira projects the team uses, where their tickets go and which ones Pilot picks up are all on one page.</p>
        <x-lifna::button size="sm" variant="secondary" class="max-sm:h-11" :href="route('settings.jira')">{{ $organisation->hasJiraSite() ? 'Open Jira settings' : 'Connect Jira' }}</x-lifna::button>
    </div>
</x-lifna::disclosure>
