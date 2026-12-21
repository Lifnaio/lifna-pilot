<x-layouts.app :title="$organisation->name.' · Super admin'" :admin="$organisation->personal ? 'workspaces' : 'teams'">
    <a href="{{ $organisation->personal ? route('admin.teams', ['show' => 'personal']) : route('admin.teams') }}" class="mb-3 inline-flex items-center gap-1 text-sm text-fg-muted hover:text-fg" data-admin-back><iconify-icon icon="lucide:arrow-left" aria-hidden="true"></iconify-icon>{{ $organisation->personal ? 'Personal workspaces' : 'Teams' }}</a>
    <x-lifna::page-header :title="$organisation->name" :subtitle="($organisation->personal ? 'Personal workspace' : 'Team').' created '.$organisation->created_at->format('j M Y')" :icon="$organisation->personal ? 'lucide:user-round' : 'lucide:building-2'" />

    @if ($organisation->trashed())
        <x-lifna::alert tone="warning" class="mb-6">This team was deleted on {{ $organisation->deleted_at->format('j M Y') }}.</x-lifna::alert>
    @endif

    @php($money = fn (float $v) => \App\Services\Reports\AiCurrency::format($v))

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        @foreach ([
            ['AI spend this month', $money($team['spend_month'])],
            ['AI spend, last 30 days', $money($team['spend_30d'])],
            ['Monthly AI budget', $organisation->monthly_ai_budget !== null ? $money((float) $organisation->monthly_ai_budget).($organisation->pause_at_budget ? ', pauses when reached' : '') : 'No budget'],
        ] as [$label, $value])
            <x-lifna::card padding="p-0">
                <div class="p-5">
                    <div class="text-sm text-fg-muted">{{ $label }}</div>
                    <div class="mt-1 text-xl font-semibold tabular-nums text-fg">{{ $value }}</div>
                </div>
            </x-lifna::card>
        @endforeach
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-lifna::card :level="2" :title="$team['members']->count().' '.str('member')->plural($team['members']->count())">
            <ul class="-my-2 divide-y divide-line">
                @foreach ($team['members'] as $member)
                    <li class="flex items-center gap-3 py-2.5">
                        <x-avatar :user="$member" class="h-8 w-8 rounded-full bg-accent-soft text-xs font-semibold text-accent-fg" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-fg">{{ $member->name }}</p>
                            <p class="truncate text-xs text-fg-muted">{{ $member->email }}</p>
                        </div>
                        <x-lifna::badge :tone="$member->membership->role === \App\Enums\OrganisationRole::Owner ? 'purple' : 'neutral'">{{ $member->membership->role->label() }}</x-lifna::badge>
                    </li>
                @endforeach
            </ul>
        </x-lifna::card>

        <div class="space-y-6">
            @if ($billingOn && ! $organisation->trashed())
                @include('admin.partials.plan', ['organisation' => $organisation, 'subscription' => $subscription])
            @endif

            <x-lifna::card :level="2" title="Connections">
                <ul class="-my-1 space-y-2 text-sm">
                    @foreach ($team['connections'] as $label => $connected)
                        <li class="flex items-center justify-between">
                            <span class="text-fg-muted">{{ $label }}</span>
                            <x-lifna::badge :tone="$connected ? 'success' : 'neutral'">{{ $connected ? 'Connected' : 'Not connected' }}</x-lifna::badge>
                        </li>
                    @endforeach
                </ul>
            </x-lifna::card>

            <x-lifna::card :level="2" padding="p-0" :title="'Repositories and tasks'">
                @if ($team['projects']->isEmpty())
                    <p class="px-5 pb-5 text-sm text-fg-muted">No repositories yet.</p>
                @else
                    <ul class="divide-y divide-line border-t border-line">
                        @foreach ($team['projects'] as $project)
                            <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                                <span class="truncate text-fg">{{ $project->name }}</span>
                                <span class="whitespace-nowrap text-fg-muted">{{ $project->tasks_count }} {{ str('task')->plural($project->tasks_count) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-lifna::card>
        </div>
    </div>

    <p class="mt-6 text-xs text-fg-muted">Super admins see counts and spend only, never task chats, plans, code or credentials. Opening this page is recorded in the team's audit trail.</p>
</x-layouts.app>
