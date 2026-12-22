<x-layouts.app :title="($personal ? 'Personal workspaces' : 'Teams').' · Super admin'" :admin="$personal ? 'workspaces' : 'teams'">
    <x-lifna::page-header :title="$personal ? 'Personal workspaces' : 'Teams'" :subtitle="$personal ? 'One-person workspaces, named after their owner' : 'Teams people work in together'" />

    @php($noun = $personal ? 'personal workspace' : 'team')
    <x-lifna::card :level="2" padding="p-0" :title="number_format($teams->total()).' '.str($noun)->plural($teams->total())" :subtitle="'Newest first. Spend is this month\'s estimate.'">
        @include('admin.partials.search', ['label' => 'Search by name', 'hidden' => $personal ? ['show' => 'personal'] : []])
        @if ($teams->isEmpty())
            <div class="px-5 pb-5">
                <x-lifna::empty-state icon="lucide:building-2" :title="$personal ? 'No personal workspaces found' : 'No teams found'" :description="filled($search) ? 'Try a different name.' : ($personal ? 'Nobody has a personal workspace yet.' : 'Nobody has created a team yet.')" />
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-y border-line bg-subtle text-left text-xs uppercase tracking-wide text-fg-muted">
                        <tr>
                            <th class="w-full px-5 py-2 font-medium">{{ $personal ? 'Workspace' : 'Team' }}</th>
                            <th class="max-sm:hidden whitespace-nowrap px-3 py-2 text-right font-medium">Members</th>
                            <th class="max-sm:hidden whitespace-nowrap px-3 py-2 text-right font-medium">Repositories</th>
                            <th class="max-[22em]:hidden whitespace-nowrap px-3 py-2 text-right font-medium">Tasks</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">AI spend</th>
                            <th class="max-sm:hidden whitespace-nowrap px-5 py-2 text-right font-medium">Created</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($teams as $team)
                            <tr data-team="{{ $team->id }}">
                                <td class="max-w-0 px-5 py-2.5 max-sm:min-w-[9rem]">
                                    <div class="flex items-center gap-2">
                                        <iconify-icon icon="{{ $team->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="flex-shrink-0 text-fg-subtle" aria-label="{{ $team->personal ? 'Personal workspace' : 'Team' }}"></iconify-icon>
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2">
                                                <a href="{{ route('admin.teams.show', $team) }}" class="block truncate text-fg hover:text-fg hover:underline">{{ $team->name }}</a>
                                                @if ($team->hasFreePlan())
                                                    <x-lifna::badge tone="success" data-free-plan>Free plan</x-lifna::badge>
                                                @endif
                                                @if ($team->hasDiscount())
                                                    <x-lifna::badge tone="info" data-discount>{{ $team->discount_percent }}% off</x-lifna::badge>
                                                @endif
                                            </div>
                                            {{-- On phones the hidden columns fold into one line under the name. --}}
                                            <p class="truncate text-xs text-fg-muted sm:hidden">{{ trans_choice('{1} 1 member|[2,*] :count members', $team->members_count) }} · {{ trans_choice('{0} no repositories|{1} 1 repository|[2,*] :count repositories', $team->repositories_count) }}<span class="min-[22em]:hidden"> · {{ trans_choice('{1} 1 task|[0,*] :count tasks', $team->tasks_count) }}</span></p>
                                            @if ($personal && $team->members->isNotEmpty())
                                                <p class="truncate text-xs text-fg-muted">{{ $team->members->first()->email }}</p>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td class="max-sm:hidden whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-fg-muted">{{ number_format($team->members_count) }}</td>
                                <td class="max-sm:hidden whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-fg-muted">{{ number_format($team->repositories_count) }}</td>
                                <td class="max-[22em]:hidden whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-fg-muted">{{ number_format($team->tasks_count) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right font-medium tabular-nums text-fg">{{ \App\Services\Reports\AiCurrency::format($team->spend_month) }}</td>
                                <td class="max-sm:hidden whitespace-nowrap px-5 py-2.5 text-right text-fg-muted">{{ $team->created_at->format('j M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('admin.partials.pager', ['paginator' => $teams])
        @endif
    </x-lifna::card>
</x-layouts.app>
