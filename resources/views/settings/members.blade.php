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

        @if ($canManage)
            <x-lifna::card title="Invite people" subtitle="They'll get an email with a link that works for 7 days, whether or not they have an account yet.">
                <form method="POST" action="{{ route('member-invitations.store') }}" class="flex flex-wrap items-start gap-2">
                    @csrf
                    <div class="min-w-56 flex-1">
                        <x-lifna::label for="invite-email" class="sr-only">Email</x-lifna::label>
                        <x-lifna::input id="invite-email" name="email" type="email" :value="old('email')" required placeholder="name@company.com" :invalid="$errors->has('email')" />
                        <x-lifna::field-error :messages="$errors->get('email')" />
                    </div>
                    <label for="invite-role" class="sr-only">Role</label>
                    <select id="invite-role" name="role" class="rounded-lg border-slate-300 py-2 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        @foreach ($roles as $option)
                            @continue($option === \App\Enums\OrganisationRole::Owner && $myRole !== \App\Enums\OrganisationRole::Owner)
                            <option value="{{ $option->value }}" @selected(old('role', 'developer') === $option->value)>{{ $option->label() }}</option>
                        @endforeach
                    </select>
                    <x-lifna::button icon="lucide:send">Send invite</x-lifna::button>
                </form>

                @if ($invitations->isNotEmpty())
                    <h4 class="mt-6 text-xs font-semibold uppercase tracking-wide text-slate-500">Pending</h4>
                    <ul class="mt-2 divide-y divide-slate-100">
                        @foreach ($invitations as $invitation)
                            @php($canTouch = $myRole === \App\Enums\OrganisationRole::Owner || $invitation->role !== \App\Enums\OrganisationRole::Owner)
                            <li class="flex flex-wrap items-center gap-3 py-3">
                                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500"><iconify-icon icon="lucide:mail"></iconify-icon></span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-slate-900">{{ $invitation->email }}</p>
                                    <p class="truncate text-xs text-slate-500">{{ $invitation->role->label() }} · invited by {{ $invitation->inviter?->name ?? 'a former member' }} · expires {{ $invitation->expires_at->diffForHumans() }}</p>
                                </div>
                                @if ($canTouch)
                                    <form method="POST" action="{{ route('member-invitations.resend', $invitation) }}">
                                        @csrf
                                        <x-lifna::button size="sm" variant="ghost" icon="lucide:refresh-cw">Resend</x-lifna::button>
                                    </form>
                                    <form method="POST" action="{{ route('member-invitations.destroy', $invitation) }}">
                                        @csrf
                                        @method('DELETE')
                                        <x-lifna::button size="sm" variant="ghost" icon="lucide:x">Revoke</x-lifna::button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-lifna::card>
        @endif

        <x-lifna::card :title="$members->count().' '.str('member')->plural($members->count())">
            <ul class="-my-2 divide-y divide-slate-100">
                @foreach ($members as $member)
                    @php($role = $member->membership->role)
                    @php($isMe = $member->is(auth()->user()))
                    @php($ownerCount ??= $members->filter(fn ($m) => $m->membership->role === \App\Enums\OrganisationRole::Owner)->count())
                    {{-- An owner may step down or leave from their own row, but never the last owner. --}}
                    @php($canEdit = $canManage && ($isMe
                        ? $myRole === \App\Enums\OrganisationRole::Owner && $ownerCount > 1
                        : ($myRole === \App\Enums\OrganisationRole::Owner || $role !== \App\Enums\OrganisationRole::Owner)))
                    <li class="flex flex-wrap items-center gap-3 py-3">
                        <x-avatar :user="$member" class="h-9 w-9 rounded-full bg-purple-100 text-sm font-semibold text-purple-800" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $member->name }} @if ($isMe)<span class="font-normal text-slate-400">(you)</span>@endif</p>
                            <p class="truncate text-xs text-slate-500">{{ $member->email }}</p>
                        </div>

                        @if ($role->canReview() && ! $role->canManageMembers() && $member->membership->approves_plans)
                            <x-lifna::badge tone="purple">Approver</x-lifna::badge>
                        @endif
                        @if ($canManage && ! $member->hasEnabledTwoFactorAuthentication())
                            <x-lifna::badge tone="neutral" data-no-two-factor>No two-step sign-in</x-lifna::badge>
                        @endif

                        @if ($canEdit)
                            <form method="POST" action="{{ route('members.update', $member) }}" class="flex items-center gap-2">
                                @csrf
                                @method('PATCH')
                                <label for="role-{{ $member->id }}" class="sr-only">Role for {{ $member->name }}</label>
                                <select id="role-{{ $member->id }}" name="role"
                                    @if ($isMe) onchange="if (confirm('Change your own role? You will no longer be an owner of this team.')) { this.form.requestSubmit() } else { this.form.reset() }" @else onchange="this.form.requestSubmit()" @endif
                                    class="rounded-lg border-slate-300 py-1.5 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                    @foreach ($roles as $option)
                                        @continue($option === \App\Enums\OrganisationRole::Owner && $myRole !== \App\Enums\OrganisationRole::Owner)
                                        <option value="{{ $option->value }}" @selected($option === $role)>{{ $option->label() }}</option>
                                    @endforeach
                                </select>
                                <noscript><x-lifna::button size="sm" variant="secondary">Save</x-lifna::button></noscript>
                            </form>
                            <form method="POST" action="{{ route('members.destroy', $member) }}" onsubmit="return confirm('{{ $isMe ? 'Leave this team? You will lose access to its projects and tasks.' : 'Remove this member from the team?' }}')">
                                @csrf
                                @method('DELETE')
                                @if ($isMe)
                                    <x-lifna::button size="sm" variant="ghost" icon="lucide:log-out">Leave</x-lifna::button>
                                @else
                                    <x-lifna::button size="sm" variant="ghost" icon="lucide:user-minus" aria-label="Remove {{ $member->name }}">Remove</x-lifna::button>
                                @endif
                            </form>
                        @else
                            <x-lifna::badge :tone="$role === \App\Enums\OrganisationRole::Owner ? 'purple' : 'neutral'">{{ $role->label() }}</x-lifna::badge>
                            @if ($isMe && $role === \App\Enums\OrganisationRole::Owner && $ownerCount === 1 && ! $organisation->personal)
                                <span class="w-full text-right text-xs text-slate-500 sm:w-auto">Make someone else an owner before you step down.</span>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-lifna::card>

        @if ($canManage)
            <x-lifna::card title="Approvers" subtitle="Who can approve a task's plan before code is written, and sign off UAT before a pull request is ready. Owners and admins always can.">
                @php($candidates = $organisation->approverCandidates())
                {{-- Listed so the card shows everyone who can approve; disabled, so they're never sent and the saved choice is untouched. --}}
                @php($alwaysApprove = $members->filter(fn ($m) => $m->membership->role->canManageMembers())->sortBy(fn ($m) => [$m->membership->role !== \App\Enums\OrganisationRole::Owner, $m->name])->values())
                <form method="POST" action="{{ route('settings.approvals') }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <fieldset>
                        <legend class="sr-only">Choose approvers</legend>
                        <ul class="-my-2 divide-y divide-slate-100">
                            @foreach ($alwaysApprove as $member)
                                <li>
                                    <label class="flex items-center gap-3 py-2.5">
                                        <input type="checkbox" checked disabled aria-describedby="always-approves-{{ $member->id }}"
                                            class="rounded border-slate-300 text-purple-700 opacity-60">
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-medium text-slate-900">{{ $member->name }} @if ($member->is(auth()->user()))<span class="font-normal text-slate-400">(you)</span>@endif</span>
                                            <span id="always-approves-{{ $member->id }}" class="block truncate text-xs text-slate-500">{{ $member->membership->role->label() }} · always approves · {{ $member->email }}</span>
                                        </span>
                                        <iconify-icon icon="lucide:lock" class="text-slate-400" aria-hidden="true"></iconify-icon>
                                    </label>
                                </li>
                            @endforeach
                            @foreach ($candidates as $candidate)
                                <li>
                                    <label class="flex cursor-pointer items-center gap-3 py-2.5">
                                        <input type="checkbox" name="approvers[]" value="{{ $candidate->id }}" @checked($candidate->membership->approves_plans)
                                            class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-medium text-slate-900">{{ $candidate->name }}</span>
                                            <span class="block truncate text-xs text-slate-500">{{ $candidate->membership->role->label() }} · {{ $candidate->email }}</span>
                                        </span>
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                    </fieldset>
                    @if ($candidates->isEmpty())
                        <p class="text-sm text-slate-600">Developers and reviewers you invite can be chosen here too.</p>
                    @else
                        <x-lifna::button variant="secondary" icon="lucide:check">Save approvers</x-lifna::button>
                    @endif
                </form>
                <p class="mt-3 text-xs text-slate-500">Agencies often invite client contacts as reviewers and tick them here, so they can approve their own projects.</p>
            </x-lifna::card>
        @endif

        @if ($myRole === \App\Enums\OrganisationRole::Owner && ! $organisation->personal)
            <x-lifna::card title="Two-step sign-in" subtitle="Ask everyone in this team for a code from an authenticator app when they sign in, as well as their password or GitHub." data-two-factor-requirement>
                @if ($organisation->requiresTwoFactor())
                    <p class="text-sm text-slate-600">Required since {{ $organisation->two_factor_required_at->toFormattedDayDateString() }}. Members who haven't turned it on can only open Your account until they do.</p>
                    <form method="POST" action="{{ route('settings.two-factor-requirement') }}" class="mt-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="required" value="0">
                        <x-lifna::button variant="secondary" icon="lucide:shield-off">Stop requiring it</x-lifna::button>
                    </form>
                @elseif (auth()->user()->hasEnabledTwoFactorAuthentication())
                    @php($without = $members->reject(fn ($m) => $m->hasEnabledTwoFactorAuthentication())->count())
                    <p class="text-sm text-slate-600">{{ $without === 0 ? 'Everyone already uses it.' : $without.' '.str('member')->plural($without).' will be asked to turn it on next time they open Pilot.' }}</p>
                    <form method="POST" action="{{ route('settings.two-factor-requirement') }}" class="mt-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="required" value="1">
                        <x-lifna::button icon="lucide:shield-check">Require two-step sign-in</x-lifna::button>
                    </form>
                @else
                    <p class="text-sm text-slate-600">Turn it on for yourself first, under <a href="{{ route('settings.account') }}#two-factor" class="font-medium text-purple-700 hover:text-purple-800">Your account</a>, so you can't be locked out.</p>
                @endif
            </x-lifna::card>
        @endif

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
