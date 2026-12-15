<x-layouts.app title="People · Super admin">
    <x-lifna::page-header title="Super admin" subtitle="Everything on this Pilot installation" icon="lucide:shield-check" />
    @include('admin.partials.tabs', ['current' => 'users'])

    <x-lifna::card padding="p-0" :title="number_format($users->total()).' '.str('person')->plural($users->total())" subtitle="Everyone with a Pilot account, newest first.">
        @include('admin.partials.search', ['label' => 'Search by name or email'])
        @if ($users->isEmpty())
            <div class="px-5 pb-5">
                <x-lifna::empty-state icon="lucide:users" title="Nobody found" description="Try a different name or email address." />
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-y border-slate-100 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="w-full px-5 py-2 font-medium">Person</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Teams</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Last seen</th>
                            <th class="whitespace-nowrap px-5 py-2 text-right font-medium">Joined</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($users as $person)
                            <tr data-user="{{ $person->id }}">
                                <td class="max-w-0 px-5 py-2.5">
                                    <div class="flex items-center gap-3">
                                        <x-avatar :user="$person" class="h-8 w-8 rounded-full bg-purple-100 text-xs font-semibold text-purple-800" />
                                        <div class="min-w-0 flex-1">
                                            <p class="flex items-center gap-2 truncate font-medium text-slate-900">
                                                <a href="{{ route('admin.users.show', $person) }}" class="truncate hover:text-purple-800">{{ $person->name }}</a>
                                                @if ($person->isSuperAdmin())
                                                    <x-lifna::badge tone="purple">Super admin</x-lifna::badge>
                                                @endif
                                                @if ($person->isErased())
                                                    <x-lifna::badge tone="neutral">Erased</x-lifna::badge>
                                                @elseif ($person->isBlocked())
                                                    <x-lifna::badge tone="danger">Blocked</x-lifna::badge>
                                                @endif
                                                @if ($person->hasLinkedGitHub())
                                                    <iconify-icon icon="lucide:github" class="text-slate-400" title="GitHub linked" aria-label="GitHub linked"></iconify-icon>
                                                @endif
                                            </p>
                                            <p class="truncate text-xs text-slate-500">{{ $person->email }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-slate-600">{{ number_format($person->organisations_count) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right text-slate-500">{{ $person->last_seen_at?->diffForHumans() ?? 'Not yet recorded' }}</td>
                                <td class="whitespace-nowrap px-5 py-2.5 text-right text-slate-500">{{ $person->created_at->format('j M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('admin.partials.pager', ['paginator' => $users])
        @endif
    </x-lifna::card>
</x-layouts.app>
