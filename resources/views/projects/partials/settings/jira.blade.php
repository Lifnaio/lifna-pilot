@php
    $jiraKeys = $project->jiraLinks->pluck('jira_project_key')->all();
    $jiraNames = array_column($jiraProjects ?? [], 'name', 'key');
    $jiraPicksUp = $project->jiraLinks->contains(fn ($link) => $link->picksUp());
    $jiraPaused = collect($pickupBlockers ?? [])->filter()->isNotEmpty();
    $jiraSummary = ! $jiraConfigured ? 'Not set up on this Pilot' : ($jiraKeys === [] ? 'No Jira projects linked'
        : \Illuminate\Support\Arr::join(array_map(fn ($key) => $jiraNames[$key] ?? $key, $jiraKeys), ', ', ' and ').($jiraPaused ? ' · automatic pick-up is paused' : ($jiraPicksUp ? ' · picks up tickets automatically' : '')));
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

        <form method="POST" action="{{ route('projects.jira', $project) }}" class="space-y-6" data-project-jira>
            @csrf
            @method('PUT')
            <section class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-fg">Jira projects <span class="font-normal text-fg-muted">on {{ $organisation->jira_site_name }}</span></h3>
                    <x-lifna::button size="sm" variant="secondary" type="button" icon="lucide:plus" data-link-add aria-controls="jira-new-link" :aria-expanded="$jiraKeys === [] ? 'true' : 'false'" :hidden="$jiraKeys === []">Add a Jira project</x-lifna::button>
                </div>
                @forelse ($project->jiraLinks as $i => $link)
                    @include('projects.partials.settings.jira-link', ['index' => $i])
                @empty
                    <p class="text-sm text-fg-muted">No Jira projects linked yet.</p>
                @endforelse
                <div id="jira-new-link" class="space-y-3" @if ($jiraKeys !== []) hidden @endif>
                    @include('projects.partials.settings.jira-link', ['index' => $project->jiraLinks->count(), 'link' => null])
                    @if ($jiraKeys !== [])
                        <x-lifna::button size="sm" variant="ghost" type="button" data-link-cancel>Don't add a project</x-lifna::button>
                    @endif
                </div>
            </section>
            @if ($repositories->count() > 1)
                @include('projects.partials.settings.jira-routes')
            @endif
            @if (count($jiraKeys) > 1)
                <p class="text-xs text-fg-muted">When you pick up a ticket by hand, the list opens on the first Jira project set to build changes.</p>
            @endif
            <x-lifna::field-error :messages="collect($errors->get('links.*'))->flatten()->unique()->all()" />
            <x-lifna::button icon="lucide:check">Save Jira settings</x-lifna::button>
        </form>
    @endif
    </div>
</x-lifna::disclosure>
