<x-layouts.app title="Teams · Super admin">
    <x-lifna::page-header title="Super admin" subtitle="Everything on this Pilot installation" icon="lucide:shield-check" />
    @include('admin.partials.tabs', ['current' => 'teams'])

    <x-lifna::card padding="p-0" :title="number_format($teams->total()).' '.str('team')->plural($teams->total())" subtitle="Teams and personal workspaces, newest first. Spend is this month's estimate.">
        @include('admin.partials.search', ['label' => 'Search by name'])
        @if ($teams->isEmpty())
            <div class="px-5 pb-5">
                <x-lifna::empty-state icon="lucide:building-2" title="No teams found" description="Try a different name." />
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-y border-slate-100 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="w-full px-5 py-2 font-medium">Team</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Members</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Projects</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Tasks</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">AI spend</th>
                            <th class="whitespace-nowrap px-5 py-2 text-right font-medium">Created</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($teams as $team)
                            <tr data-team="{{ $team->id }}">
                                <td class="max-w-0 px-5 py-2.5">
                                    <div class="flex items-center gap-2">
                                        <iconify-icon icon="{{ $team->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="flex-shrink-0 text-slate-400" aria-label="{{ $team->personal ? 'Personal workspace' : 'Team' }}"></iconify-icon>
                                        <a href="{{ route('admin.teams.show', $team) }}" class="truncate text-slate-900 hover:text-purple-700 hover:underline">{{ $team->name }}</a>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-slate-600">{{ number_format($team->members_count) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-slate-600">{{ number_format($team->projects_count) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-slate-600">{{ number_format($team->tasks_count) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right font-medium tabular-nums text-slate-900">{{ \App\Services\Reports\AiCurrency::format($team->spend_month) }}</td>
                                <td class="whitespace-nowrap px-5 py-2.5 text-right text-slate-500">{{ $team->created_at->format('j M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('admin.partials.pager', ['paginator' => $teams])
        @endif
    </x-lifna::card>
</x-layouts.app>
