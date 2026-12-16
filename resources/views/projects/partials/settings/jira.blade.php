<section id="jira" class="scroll-mt-6 space-y-4" aria-labelledby="jira-heading">
    <div>
        <h2 id="jira-heading" class="text-base font-semibold text-slate-900">Jira</h2>
        <p class="mt-1 text-sm text-slate-600">
            Which Jira projects this project picks up tickets from, and what Pilot does with them.
            The team's Jira site, the Pilot app and your Atlassian account are in <a href="{{ route('settings.jira') }}" class="font-medium text-purple-700 hover:underline">Jira settings</a>.
        </p>
    </div>

    @if (! $jiraConfigured)
        <x-lifna::card>
            <p class="text-sm text-slate-600">Jira isn't set up on this Pilot yet. Whoever runs this Pilot can follow the steps in <code>docs/jira.md</code>.</p>
        </x-lifna::card>
    @elseif (! $organisation->hasJiraSite())
        <x-lifna::card>
            <p class="text-sm text-slate-600">Connect your team's Jira site first, then choose its projects here.</p>
            <x-lifna::button variant="secondary" icon="lucide:link" class="mt-4" :href="route('settings.jira')">Connect Jira</x-lifna::button>
        </x-lifna::card>
    @else
        @unless ($connection)
            <x-lifna::alert tone="info">
                <a href="{{ route('settings.jira') }}" class="font-medium underline">Link your Atlassian account</a> to choose Jira projects and statuses from a list. Until then, type project keys.
            </x-lifna::alert>
        @endunless

        <x-lifna::card :title="'Linked Jira projects on '.$organisation->jira_site_name" subtitle="Pick-up rules, saved filters, status updates, comments and planning ahead for each Jira project." data-project-jira>
            <form method="POST" action="{{ route('projects.jira', $project) }}" class="space-y-4">
                @csrf
                @method('PUT')
                @forelse ($project->jiraLinks as $i => $link)
                    @include('projects.partials.settings.jira-link', ['index' => $i])
                @empty
                    <p class="text-sm text-slate-500">No Jira projects linked yet.</p>
                @endforelse
                <details class="rounded-lg border border-dashed border-slate-300 open:border-solid open:border-slate-200" @if ($project->jiraLinks->isEmpty()) open @endif>
                    <summary class="flex cursor-pointer list-none items-center gap-1.5 px-4 py-2.5 text-sm font-medium text-purple-700 hover:text-purple-900 [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:plus"></iconify-icon> Add a Jira project
                    </summary>
                    <div class="border-t border-slate-100">
                        @include('projects.partials.settings.jira-link', ['index' => $project->jiraLinks->count(), 'link' => null])
                    </div>
                </details>
                @if ($repositories->count() > 1)
                    @include('projects.partials.settings.jira-routes')
                @endif
                <p class="text-xs text-slate-500">When you pick up a ticket by hand, the list opens on the first Jira project set to build changes.</p>
                <x-lifna::field-error :messages="collect($errors->get('links.*'))->flatten()->unique()->all()" />
                <x-lifna::button icon="lucide:check">Save Jira settings</x-lifna::button>
            </form>
        </x-lifna::card>
    @endif
</section>
