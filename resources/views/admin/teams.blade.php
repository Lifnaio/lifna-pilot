<x-layouts.app title="Teams · Super admin">
    <x-lifna::page-header title="Super admin" subtitle="Everything on this Pilot installation" icon="lucide:shield-check" />
    @include('admin.partials.tabs', ['current' => 'teams'])

    @php($noun = $personal ? 'personal workspace' : 'team')
    <x-lifna::card padding="p-0" :title="number_format($teams->total()).' '.str($noun)->plural($teams->total())" :subtitle="$personal ? 'One-person workspaces, named after their owner, newest first. Spend is this month\'s estimate.' : 'Teams people work in together, newest first. Spend is this month\'s estimate.'">
        <nav class="flex gap-2 px-5 pb-3" aria-label="Show teams or personal workspaces">
            @foreach ([[false, 'Teams', $counts['teams']], [true, 'Personal workspaces', $counts['workspaces']]] as [$isPersonal, $label, $count])
                <a href="{{ route('admin.teams', $isPersonal ? ['show' => 'personal'] : []) }}" @if ($isPersonal === $personal) aria-current="page" @endif
                    @class([
                        'inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium',
                        'bg-purple-100 text-purple-800' => $isPersonal === $personal,
                        'bg-slate-100 text-slate-600 hover:bg-slate-200' => $isPersonal !== $personal,
                    ])>{{ $label }} <span class="tabular-nums">{{ number_format($count) }}</span></a>
            @endforeach
        </nav>
        @include('admin.partials.search', ['label' => 'Search by name', 'hidden' => $personal ? ['show' => 'personal'] : []])
        @if ($teams->isEmpty())
            <div class="px-5 pb-5">
                <x-lifna::empty-state icon="lucide:building-2" :title="$personal ? 'No personal workspaces found' : 'No teams found'" :description="filled($search) ? 'Try a different name.' : ($personal ? 'Nobody has a personal workspace yet.' : 'Nobody has created a team yet.')" />
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-y border-slate-100 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="w-full px-5 py-2 font-medium">{{ $personal ? 'Workspace' : 'Team' }}</th>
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
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2">
                                                <a href="{{ route('admin.teams.show', $team) }}" class="block truncate text-slate-900 hover:text-purple-700 hover:underline">{{ $team->name }}</a>
                                                @if ($team->hasFreePlan())
                                                    <x-lifna::badge tone="success" data-free-plan>Free plan</x-lifna::badge>
                                                @endif
                                                @if ($team->hasDiscount())
                                                    <x-lifna::badge tone="info" data-discount>{{ $team->discount_percent }}% off</x-lifna::badge>
                                                @endif
                                            </div>
                                            @if ($personal && $team->members->isNotEmpty())
                                                <p class="truncate text-xs text-slate-500">{{ $team->members->first()->email }}</p>
                                            @endif
                                        </div>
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
