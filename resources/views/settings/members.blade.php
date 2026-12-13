@php($canManage = $myRole?->canManageMembers() && ! $organisation->personal)
<x-layouts.app title="Members">
    <x-lifna::page-header title="Members" :subtitle="$organisation->name" icon="lucide:users" />

    <div class="max-w-3xl space-y-6">
        @if ($organisation->personal)
            <x-lifna::alert tone="info" title="This is your personal workspace">
                Only you can see it. To work with other people, create a team.
                <x-slot:actions>
                    <x-lifna::button size="sm" icon="lucide:plus" :href="route('teams.create')">New team</x-lifna::button>
                </x-slot:actions>
            </x-lifna::alert>
        @endif

        <x-lifna::card :title="$members->count().' '.str('member')->plural($members->count())">
            <ul class="-my-2 divide-y divide-slate-100">
                @foreach ($members as $member)
                    @php($role = $member->membership->role)
                    @php($isMe = $member->is(auth()->user()))
                    @php($canEdit = $canManage && ! $isMe && ($myRole === \App\Enums\OrganisationRole::Owner || $role !== \App\Enums\OrganisationRole::Owner))
                    <li class="flex flex-wrap items-center gap-3 py-3">
                        <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-purple-100 text-sm font-semibold text-purple-800">{{ mb_strtoupper(mb_substr($member->name, 0, 1)) }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $member->name }} @if ($isMe)<span class="font-normal text-slate-400">(you)</span>@endif</p>
                            <p class="truncate text-xs text-slate-500">{{ $member->email }}</p>
                        </div>

                        @if ($canEdit)
                            <form method="POST" action="{{ route('members.update', $member) }}" class="flex items-center gap-2">
                                @csrf
                                @method('PATCH')
                                <label for="role-{{ $member->id }}" class="sr-only">Role for {{ $member->name }}</label>
                                <select id="role-{{ $member->id }}" name="role" onchange="this.form.requestSubmit()"
                                    class="rounded-lg border-slate-300 py-1.5 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                    @foreach ($roles as $option)
                                        @continue($option === \App\Enums\OrganisationRole::Owner && $myRole !== \App\Enums\OrganisationRole::Owner)
                                        <option value="{{ $option->value }}" @selected($option === $role)>{{ $option->label() }}</option>
                                    @endforeach
                                </select>
                                <noscript><x-lifna::button size="sm" variant="secondary">Save</x-lifna::button></noscript>
                            </form>
                            <form method="POST" action="{{ route('members.destroy', $member) }}" onsubmit="return confirm('Remove this member from the team?')">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button size="sm" variant="ghost" icon="lucide:user-minus" aria-label="Remove {{ $member->name }}">Remove</x-lifna::button>
                            </form>
                        @else
                            <x-lifna::badge :tone="$role === \App\Enums\OrganisationRole::Owner ? 'purple' : 'neutral'">{{ $role->label() }}</x-lifna::badge>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-lifna::card>

        <x-lifna::card title="What each role can do">
            <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[8rem_1fr]">
                @foreach ($roles as $option)
                    <dt class="font-medium text-slate-900">{{ $option->label() }}</dt>
                    <dd class="text-slate-600">{{ $option->description() }}</dd>
                @endforeach
            </dl>
        </x-lifna::card>

        @unless ($organisation->personal)
            <x-lifna::card title="Leave team" subtitle="You'll lose access to its projects and tasks. Your past work stays.">
                <form method="POST" action="{{ route('members.destroy', auth()->user()) }}" onsubmit="return confirm('Leave this team?')">
                    @csrf
                    @method('DELETE')
                    <x-lifna::button variant="secondary" icon="lucide:log-out">Leave {{ $organisation->name }}</x-lifna::button>
                </form>
            </x-lifna::card>
        @endunless
    </div>
</x-layouts.app>
