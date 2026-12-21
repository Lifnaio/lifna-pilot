@php
    $jiraKeys = $project->jiraLinks->pluck('jira_project_key')->all();
    $jiraSummary = ! $jiraConfigured ? 'Not set up on this Pilot' : ($jiraKeys === [] ? 'No Jira projects linked' : \Illuminate\Support\Arr::join($jiraKeys, ', ', ' and ').' linked');
    // The Jira form is the only one on this page without a form marker, so a refused save with no marker is its own.
    $jiraOpen = $errors->any() && old('form') === null;
@endphp
<x-lifna::disclosure id="jira" :level="2" :framed="false" title="Jira" :summary="$jiraSummary" :open="$jiraOpen" data-defaults-section="jira">
    <div class="space-y-4 bg-canvas/60 px-4 py-4 sm:px-5">
        <p class="text-sm text-fg-muted">
            Which Jira projects the team picks up tickets from, which repository each one sends tickets to, and what Pilot does with them.
            The team's Jira site, the Pilot app and your Atlassian account are in <a href="{{ route('settings.jira') }}" class="font-medium text-accent-fg hover:underline">Jira settings</a>.
        </p>

    @if (! $jiraConfigured)
        <x-lifna::card>
            <p class="text-sm text-fg-muted">Jira isn't set up on this Pilot yet. Whoever runs this Pilot can follow the steps in <code>docs/jira.md</code>.</p>
        </x-lifna::card>
    @elseif (! $organisation->hasJiraSite())
        <x-lifna::card>
            <p class="text-sm text-fg-muted">Connect your team's Jira site first, then choose its projects here.</p>
            <x-lifna::button variant="secondary" icon="lucide:link" class="mt-4" :href="route('settings.jira')">Connect Jira</x-lifna::button>
        </x-lifna::card>
    @else
        @unless ($connection)
            <x-lifna::alert tone="info">
                <a href="{{ route('settings.jira') }}" class="font-medium underline">Link your Atlassian account</a> to choose Jira projects and statuses from a list. Until then, type project keys.
            </x-lifna::alert>
        @endunless

        <x-lifna::card :level="2" :title="'Linked Jira projects on '.$organisation->jira_site_name" subtitle="Pick-up rules, saved filters, status updates, comments and planning ahead for each Jira project." data-project-jira>
            <form method="POST" action="{{ route('projects.jira', $project) }}" class="space-y-4">
                @csrf
                @method('PUT')
                @forelse ($project->jiraLinks as $i => $link)
                    @include('projects.partials.settings.jira-link', ['index' => $i])
                @empty
                    <p class="text-sm text-fg-muted">No Jira projects linked yet.</p>
                @endforelse
                <details class="rounded-control border border-dashed border-line-strong open:border-solid open:border-line" @if ($project->jiraLinks->isEmpty()) open @endif>
                    <summary class="flex cursor-pointer list-none items-center gap-1.5 px-4 py-2.5 text-sm font-medium text-accent-fg hover:text-fg [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:plus"></iconify-icon> Add a Jira project
                    </summary>
                    <div class="border-t border-line">
                        @include('projects.partials.settings.jira-link', ['index' => $project->jiraLinks->count(), 'link' => null])
                    </div>
                </details>
                @if ($repositories->count() > 1)
                    @include('projects.partials.settings.jira-routes')
                @endif
                <p class="text-xs text-fg-muted">When you pick up a ticket by hand, the list opens on the first Jira project set to build changes.</p>
                <x-lifna::field-error :messages="collect($errors->get('links.*'))->flatten()->unique()->all()" />
                <x-lifna::button icon="lucide:check">Save Jira settings</x-lifna::button>
            </form>
        </x-lifna::card>
    @endif
    </div>
</x-lifna::disclosure>
