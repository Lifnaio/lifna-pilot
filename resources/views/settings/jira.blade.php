<x-layouts.app title="Jira">
    <x-lifna::page-header title="Jira" :subtitle="$organisation->name" icon="lucide:ticket" />

    <div class="max-w-2xl space-y-6">
        @if ($error)
            <x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert>
        @endif

        @unless ($configured)
            <x-lifna::card title="Jira isn't set up on this Pilot yet">
                <p class="text-sm text-slate-600">Whoever runs this Pilot needs to register an Atlassian OAuth app and set <code>ATLASSIAN_CLIENT_ID</code> and <code>ATLASSIAN_CLIENT_SECRET</code>. The steps are in <code>docs/jira.md</code>.</p>
            </x-lifna::card>
        @else
            <x-lifna::card title="Team Jira site" subtitle="Tickets are picked up from one Jira site per team.">
                @if ($organisation->hasJiraSite())
                    <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                        <x-lifna::status-dot tone="success" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-emerald-900">{{ $organisation->jira_site_name }}</p>
                            <p class="truncate text-emerald-800">{{ $organisation->jira_site_url }} · {{ $linkedCount }} {{ \Illuminate\Support\Str::plural('person', $linkedCount) }} linked</p>
                        </div>
                        @can('manageIntegrations', $organisation)
                            <form method="POST" action="{{ route('settings.jira.site.destroy') }}" onsubmit="return confirm('Disconnect Jira? Everyone in this team will need to link their Atlassian account again. Imported tasks stay.')">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:unplug">Disconnect</x-lifna::button>
                            </form>
                        @endcan
                    </div>
                @elseif ($sites !== [])
                    <form method="POST" action="{{ route('settings.jira.site') }}" class="space-y-3">
                        @csrf
                        <p class="text-sm text-slate-600">Your Atlassian account can open more than one Jira site. Choose the one this team works in.</p>
                        <fieldset class="space-y-2">
                            <legend class="sr-only">Jira site</legend>
                            @foreach ($sites as $site)
                                <label class="flex items-center gap-3 rounded-lg border border-slate-200 px-4 py-3 text-sm has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50">
                                    <input type="radio" name="cloud_id" value="{{ $site['id'] }}" required class="text-purple-700 focus:ring-purple-700">
                                    <span class="min-w-0"><span class="block font-medium text-slate-900">{{ $site['name'] }}</span><span class="block truncate text-slate-500">{{ $site['url'] }}</span></span>
                                </label>
                            @endforeach
                        </fieldset>
                        <x-lifna::button icon="lucide:check">Use this site</x-lifna::button>
                    </form>
                @elsecan('manageIntegrations', $organisation)
                    <p class="mb-4 text-sm text-slate-600">Sign in with Atlassian to choose your team's Jira site. You'll be asked to let Pilot read Jira tickets. Pilot can't change anything in Jira yet.</p>
                    <form method="POST" action="{{ route('jira.connect') }}">
                        @csrf
                        <x-lifna::button icon="lucide:link">Connect Jira</x-lifna::button>
                    </form>
                @else
                    <p class="text-sm text-slate-600">No Jira site is connected yet. Ask an owner or admin to connect it.</p>
                @endif
            </x-lifna::card>

            @if ($organisation->hasJiraSite())
                <x-lifna::card title="Your Atlassian account" subtitle="Each person links their own account, so Pilot only shows the tickets you can see in Jira.">
                    @if ($connection)
                        <div class="flex items-center gap-3">
                            <x-lifna::badge tone="success">Linked</x-lifna::badge>
                            <p class="flex-1 text-sm text-slate-600">Linked {{ $connection->created_at->diffForHumans() }}.</p>
                            <form method="POST" action="{{ route('settings.jira.unlink') }}">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:unlink">Unlink</x-lifna::button>
                            </form>
                        </div>
                    @else
                        <form method="POST" action="{{ route('jira.connect') }}">
                            @csrf
                            <x-lifna::button icon="lucide:link">Link my Atlassian account</x-lifna::button>
                        </form>
                    @endif
                </x-lifna::card>
            @endif

            @if ($organisation->hasJiraSite() && $projects->isNotEmpty())
                <x-lifna::card title="Linked Jira projects" subtitle="Choose which Jira projects each Pilot project picks up tickets from, and what Pilot does with them.">
                    <form method="POST" action="{{ route('settings.jira.projects') }}" class="space-y-6">
                        @csrf
                        @method('PUT')
                        @foreach ($projects as $project)
                            <section class="space-y-3 border-t border-slate-100 pt-5 first-of-type:border-t-0 first-of-type:pt-0" aria-labelledby="jira-project-{{ $project->id }}">
                                <h3 id="jira-project-{{ $project->id }}" class="text-sm font-semibold text-slate-900">{{ $project->name }}</h3>
                                @forelse ($project->jiraLinks as $i => $link)
                                    @include('settings.partials.jira-link', ['index' => $i])
                                @empty
                                    <p class="text-sm text-slate-500">No Jira projects linked yet.</p>
                                @endforelse
                                <details class="rounded-lg border border-dashed border-slate-300 open:border-solid open:border-slate-200">
                                    <summary class="flex cursor-pointer list-none items-center gap-1.5 px-4 py-2.5 text-sm font-medium text-purple-700 hover:text-purple-900 [&::-webkit-details-marker]:hidden">
                                        <iconify-icon icon="lucide:plus"></iconify-icon> Add a Jira project
                                    </summary>
                                    <div class="border-t border-slate-100">
                                        @include('settings.partials.jira-link', ['index' => $project->jiraLinks->count(), 'link' => null])
                                    </div>
                                </details>
                                @if ($project->repositories->count() > 1)
                                    @include('settings.partials.jira-routes')
                                @endif
                            </section>
                        @endforeach
                        <p class="text-xs text-slate-500">When you pick up a ticket by hand, the list opens on the first Jira project set to build changes.</p>
                        <x-lifna::field-error :messages="collect($errors->get('links.*'))->flatten()->unique()->all()" />
                        <x-lifna::button icon="lucide:check">Save</x-lifna::button>
                    </form>
                </x-lifna::card>
            @endif
        @endunless
    </div>
</x-layouts.app>
