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
                <x-lifna::card title="Jira projects for each Pilot project" subtitle="The Jira picker starts in a project's first Work link. With pickup on, any ticket labelled {{ $pickupLabel }} in that Jira project becomes a task by itself.">
                    <form method="POST" action="{{ route('settings.jira.projects') }}" class="space-y-5">
                        @csrf
                        @method('PUT')
                        @foreach ($projects as $project)
                            <fieldset class="space-y-2 border-t border-slate-100 pt-4 first-of-type:border-t-0 first-of-type:pt-0">
                                <legend class="sr-only">{{ $project->name }}</legend>
                                <p class="text-sm font-semibold text-slate-900" aria-hidden="true">{{ $project->name }}</p>
                                @foreach ([...$project->jiraLinks, null] as $i => $link)
                                    @php($field = "links[{$project->id}][{$i}]")
                                    <div @class(['rounded-lg border px-3 py-2.5', 'border-slate-200' => $link, 'border-dashed border-slate-200' => ! $link])>
                                        <div class="flex flex-wrap items-center gap-2">
                                            @if ($jiraProjects !== [])
                                                <select name="{{ $field }}[key]" aria-label="Jira project" class="min-w-0 flex-1 rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                                    <option value="">{{ $link ? 'Remove this link' : 'Add a Jira project…' }}</option>
                                                    @foreach ($jiraProjects as $option)
                                                        <option value="{{ $option['key'] }}" @selected($link?->jira_project_key === $option['key'])>{{ $option['name'] }} ({{ $option['key'] }})</option>
                                                    @endforeach
                                                    @if ($link && ! in_array($link->jira_project_key, array_column($jiraProjects, 'key'), true))
                                                        <option value="{{ $link->jira_project_key }}" selected>{{ $link->jira_project_key }}</option>
                                                    @endif
                                                </select>
                                            @else
                                                <x-lifna::input name="{{ $field }}[key]" :value="$link?->jira_project_key" placeholder="{{ $link ? '' : 'Add a project key, like SHOP' }}" aria-label="Jira project key" maxlength="50" class="min-w-0 flex-1 font-mono uppercase" />
                                            @endif
                                            <select name="{{ $field }}[purpose]" aria-label="Purpose" class="rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                                @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
                                                    <option value="{{ $value }}" @selected(($link?->purpose ?? 'work') === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1 text-sm text-slate-700">
                                            <label class="inline-flex items-center gap-2">
                                                <input type="checkbox" name="{{ $field }}[pickup]" value="1" @checked($link?->pickup_by) class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                Pick up tickets labelled <span class="font-mono text-xs">{{ $pickupLabel }}</span>
                                            </label>
                                            <label class="inline-flex items-center gap-2">
                                                <input type="checkbox" name="{{ $field }}[overnight]" value="1" @checked($link?->pickup_overnight) class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                Plan them overnight at half price
                                            </label>
                                        </div>
                                        @if ($link && ($blocker = $pickupBlockers[$link->id] ?? null))
                                            <p class="mt-1.5 flex items-center gap-1.5 text-xs text-amber-700"><iconify-icon icon="lucide:pause-circle"></iconify-icon> Pickup is paused. {{ $blocker }}</p>
                                        @elseif ($link?->picksUp())
                                            <p class="mt-1.5 flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:radar"></iconify-icon> Checks every 5 minutes as {{ $link->pickupUser->name }}, up to {{ config('pilot.jira.pickup_per_run') }} tickets at a time.</p>
                                        @endif
                                    </div>
                                @endforeach
                            </fieldset>
                        @endforeach
                        <x-lifna::field-error :messages="collect($errors->get('links.*'))->flatten()->unique()->all()" />
                        <x-lifna::button icon="lucide:check">Save</x-lifna::button>
                    </form>
                </x-lifna::card>
            @endif
        @endunless
    </div>
</x-layouts.app>
