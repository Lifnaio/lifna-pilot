<x-settings-page current="integrations" title="Jira" :subtitle="$organisation->name">

    <div class="space-y-6">
        @if ($error)
            <x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert>
        @endif

        @unless ($configured)
            <x-lifna::card :level="2" title="Jira isn't set up on this Pilot yet">
                <p class="text-sm text-fg-muted">Whoever runs this Pilot needs to register an Atlassian OAuth app and set <code>ATLASSIAN_CLIENT_ID</code> and <code>ATLASSIAN_CLIENT_SECRET</code>. The steps are in <code>docs/jira.md</code>.</p>
            </x-lifna::card>
        @else
            <x-lifna::card :level="2" title="Team Jira site" subtitle="Tickets are picked up from one Jira site per team.">
                <x-slot:actions><x-lifna::brand-logo :brand="'jira'" size="lg" /></x-slot:actions>
                @if ($organisation->hasJiraSite())
                    <div class="flex items-center gap-3 rounded-control border border-success-line bg-success-soft px-4 py-3">
                        <x-lifna::status-dot tone="success" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-success-fg">{{ $organisation->jira_site_name }}</p>
                            <p class="truncate text-success-fg">{{ $organisation->jira_site_url }} · {{ $linkedCount }} {{ \Illuminate\Support\Str::plural('person', $linkedCount) }} linked</p>
                        </div>
                        @can('manageIntegrations', $organisation)
                            <form method="POST" action="{{ route('settings.jira.site.destroy') }}" data-confirm="Disconnect Jira? Everyone in this team will need to link their Atlassian account again. Imported tasks stay.">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:unplug">Disconnect</x-lifna::button>
                            </form>
                        @endcan
                    </div>
                @elseif ($sites !== [])
                    <form method="POST" action="{{ route('settings.jira.site') }}" class="space-y-3">
                        @csrf
                        <p class="text-sm text-fg-muted">Your Atlassian account can open more than one Jira site. Choose the one this team works in.</p>
                        <fieldset class="space-y-2">
                            <legend class="sr-only">Jira site</legend>
                            @foreach ($sites as $site)
                                <label class="flex items-center gap-3 rounded-control border border-line px-4 py-3 text-sm has-[:checked]:border-fg">
                                    <input type="radio" name="cloud_id" value="{{ $site['id'] }}" required class="text-accent-fg focus:ring-accent">
                                    <span class="min-w-0"><span class="block font-medium text-fg">{{ $site['name'] }}</span><span class="block truncate text-fg-muted">{{ $site['url'] }}</span></span>
                                </label>
                            @endforeach
                        </fieldset>
                        <x-lifna::button icon="lucide:check">Use this site</x-lifna::button>
                    </form>
                @elsecan('manageIntegrations', $organisation)
                    <p class="mb-4 text-sm text-fg-muted">Sign in with Atlassian to choose your team's Jira site. You'll be asked to let Pilot read Jira tickets. Pilot can't change anything in Jira yet.</p>
                    <form method="POST" action="{{ route('jira.connect') }}">
                        @csrf
                        <x-lifna::button><x-lifna::brand-logo brand="jira" size="sm" mono class="-ml-0.5" />Connect Jira</x-lifna::button>
                    </form>
                @else
                    <p class="text-sm text-fg-muted">No Jira site is connected yet. Ask an owner or admin to connect it.</p>
                @endif
            </x-lifna::card>

            @if ($organisation->hasJiraSite() && $appConfigured)
                <x-lifna::card :level="2" title="Pilot in Jira" subtitle="Let comments, status moves and picked-up tickets show as Pilot in Jira, not as a person.">
                    @if ($organisation->usesJiraApp())
                        @if ($appInstallation?->isWorking())
                            <div class="flex items-center gap-3">
                                <x-lifna::badge tone="success">On</x-lifna::badge>
                                <p class="flex-1 text-sm text-fg-muted">Pilot works in Jira as the Pilot app. Turned on by {{ $organisation->jiraAppEnabler?->name ?? 'a former member' }} {{ $organisation->jira_app_enabled_at->diffForHumans() }}.</p>
                            </div>
                        @else
                            <x-lifna::alert tone="danger">The Pilot app hasn't checked in from {{ $organisation->jira_site_name }} in the last few hours, so it may have been removed. Until it does, Pilot won't comment on or move tickets, and won't pick any up. Check it's still listed in Jira under Apps, Manage your apps.</x-lifna::alert>
                        @endif
                        <p class="mt-3 text-xs text-fg-muted">Searching and picking up tickets by hand still use each person's own Atlassian account.</p>
                        @can('manageIntegrations', $organisation)
                            <form method="POST" action="{{ route('settings.jira.app.destroy') }}" class="mt-3">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:user-round">Go back to working as people</x-lifna::button>
                            </form>
                        @endcan
                    @elseif ($appInstallation?->isWorking())
                        <p class="text-sm text-fg-muted">The Pilot app is installed on {{ $organisation->jira_site_name }}. Once it's on, Pilot picks up tickets, moves them and posts comments as Pilot. Each comment is still approved by someone in your team first.</p>
                        <p class="mt-2 text-sm text-fg-muted">In Jira, give the app access only to the projects Pilot works on. A Jira admin on {{ $organisation->jira_site_name }} has to turn this on.</p>
                        @can('manageIntegrations', $organisation)
                            <form method="POST" action="{{ route('settings.jira.app') }}" class="mt-4">
                                @csrf
                                <x-lifna::button icon="lucide:bot">Work as the Pilot app</x-lifna::button>
                            </form>
                        @endcan
                    @else
                        <p class="text-sm text-fg-muted">A Jira admin installs the Pilot app on {{ $organisation->jira_site_name }} once. It doesn't take up a Jira licence.</p>
                        @if (config('services.atlassian.forge_install_url'))
                            <x-lifna::button :href="config('services.atlassian.forge_install_url')" target="_blank" rel="noopener" variant="secondary" icon="lucide:external-link" class="mt-4">Install the Pilot app in Jira</x-lifna::button>
                        @else
                            <p class="mt-2 text-sm text-fg-muted">Ask whoever runs this Pilot for the app's install link.</p>
                        @endif
                        <p class="mt-3 text-xs text-fg-muted">After installing, reload this page. It can take a minute to show up.</p>
                    @endif
                </x-lifna::card>
            @endif

            @if ($organisation->hasJiraSite())
                <x-lifna::card :level="2" title="Your Atlassian account" subtitle="Each person links their own account, so Pilot only shows the tickets you can see in Jira.">
                    <x-slot:actions><x-lifna::brand-logo :brand="'atlassian'" size="lg" /></x-slot:actions>
                    @if ($connection)
                        <div class="flex items-center gap-3">
                            <x-lifna::badge tone="success">Linked</x-lifna::badge>
                            <p class="flex-1 text-sm text-fg-muted">Linked {{ $connection->created_at->diffForHumans() }}.</p>
                            <form method="POST" action="{{ route('settings.jira.unlink') }}">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:unlink">Unlink</x-lifna::button>
                            </form>
                        </div>
                    @else
                        <form method="POST" action="{{ route('jira.connect') }}">
                            @csrf
                            <x-lifna::button><x-lifna::brand-logo brand="atlassian" size="sm" mono class="-ml-0.5" />Link my Atlassian account</x-lifna::button>
                        </form>
                    @endif
                </x-lifna::card>
            @endif

            @if ($accountMatches->isNotEmpty())
                <x-lifna::card :level="2" title="Jira accounts confirmed by hand" subtitle="Used when a ticket is assigned to someone whose account Pilot can't find by itself." data-jira-accounts>
                    <ul class="divide-y divide-line">
                        @foreach ($accountMatches as $match)
                            <li class="flex items-center justify-between gap-3 py-3 text-sm first:pt-0 last:pb-0">
                                <span class="min-w-0">
                                    <span class="block break-words text-fg">{{ $match->user->name }} is {{ $match->account_name }} in Jira</span>
                                    <span class="block text-xs text-fg-muted">Confirmed by {{ $match->confirmer?->name ?? 'a former member' }} on {{ $match->updated_at->format('j M Y') }}</span>
                                </span>
                                @if ($canRemoveMatches || $match->user_id === auth()->id())
                                    <form method="POST" action="{{ route('settings.jira.accounts.destroy', $match) }}">
                                        @csrf
                                        @method('DELETE')
                                        <x-lifna::button size="sm" variant="secondary" class="max-sm:h-10" aria-label="Remove {{ $match->user->name }}'s Jira account">Remove</x-lifna::button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::card>
            @endif

            @if ($organisation->hasJiraSite() && $projects->isNotEmpty())
                <x-lifna::card :level="2" title="Jira projects" subtitle="Which Jira projects Pilot works from, their pick-up rules, plan ahead and comments are part of the repository defaults." data-jira-project-list>
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="flex min-w-0 flex-1 flex-wrap gap-1.5">
                            @forelse ($projects->flatMap->jiraLinks as $link)
                                <x-lifna::badge>{{ $link->jira_project_key }}</x-lifna::badge>
                            @empty
                                <span class="text-xs text-fg-muted">No Jira projects linked yet.</span>
                            @endforelse
                        </div>
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:settings" :href="route('settings.defaults').'#jira'">Repository defaults</x-lifna::button>
                    </div>
                </x-lifna::card>
            @endif
        @endunless
    </div>
</x-settings-page>
