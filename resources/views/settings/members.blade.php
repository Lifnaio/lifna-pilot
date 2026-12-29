@php $canManage = $myRole?->canManageMembers() && ! $organisation->personal; @endphp
<x-settings-page current="members" width="max-w-6xl" title="Members" :subtitle="'Who is in '.$organisation->name.' and what each person may do'">

    <div class="space-y-6">
        @if ($organisation->personal)
            <x-lifna::alert tone="info" title="This is your personal workspace">
                Only you can see it. To work with other people, create a team.
                <x-slot:actions>
                    <x-lifna::button size="sm" icon="lucide:plus" :href="route('teams.create')">New team</x-lifna::button>
                </x-slot:actions>
            </x-lifna::alert>
        @endif

        @if ($canManage)
            <x-lifna::settings-section title="Invite people" description="They get an email with a link that works for 7 days, whether or not they have an account yet.">
                <div class="p-4 sm:p-5">
                    <form method="POST" action="{{ route('member-invitations.store') }}" class="flex flex-wrap items-start gap-2">
                        @csrf
                        <div class="min-w-0 flex-[1_1_14rem]">
                            <x-lifna::label for="invite-email" class="sr-only">Email address</x-lifna::label>
                            <x-lifna::input id="invite-email" name="email" type="email" :value="old('email')" required placeholder="name@company.com" :invalid="$errors->has('email')" />
                            <x-lifna::field-error :messages="$errors->get('email')" />
                        </div>
                        <div class="w-36">
                            <label for="invite-role" class="sr-only">Role</label>
                            <x-lifna::select id="invite-role" name="role">
                                @foreach ($roles as $option)
                                    @continue($option === \App\Enums\OrganisationRole::Owner && $myRole !== \App\Enums\OrganisationRole::Owner)
                                    <option value="{{ $option->value }}" @selected(old('role', 'developer') === $option->value)>{{ $option->label() }}</option>
                                @endforeach
                            </x-lifna::select>
                        </div>
                        <x-lifna::button class="max-sm:!h-10">Send invite</x-lifna::button>
                    </form>

                    @if ($invitations->isNotEmpty())
                        <h3 class="mt-5 text-xs font-medium text-fg-muted">Waiting to join</h3>
                        <ul class="mt-1 divide-y divide-line">
                            @foreach ($invitations as $invitation)
                                @php $canTouch = $myRole === \App\Enums\OrganisationRole::Owner || $invitation->role !== \App\Enums\OrganisationRole::Owner; @endphp
                                <li class="flex flex-wrap items-center gap-2 py-2.5">
                                    <div class="min-w-0 flex-[1_1_16rem]">
                                        <p class="flex min-w-0 flex-wrap items-center gap-2 text-sm font-medium text-fg"><span class="[overflow-wrap:anywhere]">{{ $invitation->email }}</span>@if ($invitation->expires_at->isPast())<x-lifna::badge tone="warning">Expired</x-lifna::badge>@endif</p>
                                        <p class="text-xs text-fg-muted">{{ $invitation->role->label() }} · invited by {{ $invitation->inviter?->name ?? 'a former member' }} · {{ $invitation->expires_at->isPast() ? 'expired' : 'expires' }} {{ $invitation->expires_at->diffForHumans() }}</p>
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
                </div>
            </x-lifna::settings-section>

            {{-- Approvers and testers each save as one set, so every switch in a column belongs to its form and sends it on change. --}}
            <form id="approvers-form" method="POST" action="{{ route('settings.approvals') }}">
                @csrf
                @method('PUT')
            </form>
            <form id="testers-form" method="POST" action="{{ route('settings.testers') }}">
                @csrf
                @method('PUT')
            </form>
        @endif

        @php $ownerCount = $members->filter(fn ($m) => $m->membership->role === \App\Enums\OrganisationRole::Owner)->count(); @endphp
        <section aria-labelledby="members-heading">
            <h2 id="members-heading" class="mb-2 text-sm font-semibold text-fg">{{ $members->count() }} {{ str('member')->plural($members->count()) }}</h2>
            <x-lifna::table caption="Members">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Person</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Role</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Approves plans</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Signs off testing</th>
                        @if ($canManage)
                            <th scope="col" class="whitespace-nowrap px-4 py-2.5 font-medium">Two-factor</th>
                        @endif
                        <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($members as $member)
                        @php
                            $role = $member->membership->role;
                            $isMe = $member->is(auth()->user());
                            // An owner may step down or leave from their own row, but never the last owner.
                            $canEdit = $canManage && ($isMe
                                ? $myRole === \App\Enums\OrganisationRole::Owner && $ownerCount > 1
                                : ($myRole === \App\Enums\OrganisationRole::Owner || $role !== \App\Enums\OrganisationRole::Owner));
                        @endphp
                        <tr data-member="{{ $member->id }}">
                            <td data-primary class="px-4 py-3">
                                <span class="flex items-center gap-2.5">
                                    <x-avatar :user="$member" class="h-7 w-7 flex-shrink-0 rounded-full bg-subtle text-[0.6875rem] font-medium text-fg" />
                                    <span class="min-w-0">
                                        <span class="block break-words font-medium text-fg">{{ $member->name }} @if ($isMe)<span class="whitespace-nowrap font-normal text-fg-subtle">(you)</span>@endif</span>
                                        <span class="block break-words text-xs text-fg-muted">{{ $member->email }}</span>
                                    </span>
                                </span>
                            </td>
                            <td data-label="Role" class="px-4 py-3">
                                @if ($canEdit)
                                    <form method="POST" action="{{ route('members.update', $member) }}" class="flex items-center gap-2">
                                        @csrf
                                        @method('PATCH')
                                        <label for="role-{{ $member->id }}" class="sr-only">Role for {{ $member->name }}</label>
                                        <x-lifna::select id="role-{{ $member->id }}" name="role" class="!w-32"
                                            data-auto-submit :data-confirm="$isMe ? 'Change your own role? You will no longer be an owner of this team.' : null">
                                            @foreach ($roles as $option)
                                                @continue($option === \App\Enums\OrganisationRole::Owner && $myRole !== \App\Enums\OrganisationRole::Owner)
                                                <option value="{{ $option->value }}" @selected($option === $role)>{{ $option->label() }}</option>
                                            @endforeach
                                        </x-lifna::select>
                                        <noscript><x-lifna::button size="sm" variant="secondary">Save</x-lifna::button></noscript>
                                    </form>
                                @else
                                    {{ $role->label() }}
                                    @if ($isMe && $role === \App\Enums\OrganisationRole::Owner && $ownerCount === 1 && ! $organisation->personal)
                                        <span class="block text-xs text-fg-muted">Make someone else an owner before you step down.</span>
                                    @endif
                                @endif
                            </td>
                            <td data-label="Approves plans" class="px-4 py-3">
                                @if ($role->canManageMembers())
                                    <span class="text-fg-muted" data-always-approves>Always ({{ lcfirst($role->label()) }})</span>
                                @elseif (! $role->canReview())
                                    <span class="text-fg-muted">No ({{ lcfirst($role->label()) }})</span>
                                @elseif ($canManage && ! $organisation->personal)
                                    <x-lifna::toggle form="approvers-form" name="approvers[]" :value="$member->id" :checked="(bool) $member->membership->approves_plans" data-auto-submit :label="'Approves plans: '.$member->name" />
                                @else
                                    {{ $member->membership->approves_plans ? 'Yes' : 'No' }}
                                @endif
                            </td>
                            <td data-label="Signs off testing" class="px-4 py-3">
                                @if ($role->canManageMembers())
                                    <span class="text-fg-muted">Always ({{ lcfirst($role->label()) }})</span>
                                @elseif (! $role->canReview())
                                    <span class="text-fg-muted">No ({{ lcfirst($role->label()) }})</span>
                                @elseif ($member->membership->approves_plans)
                                    <span class="text-fg-muted" data-tests-as-approver>Yes, as an approver</span>
                                @elseif ($canManage && ! $organisation->personal)
                                    <x-lifna::toggle form="testers-form" name="testers[]" :value="$member->id" :checked="$member->membership->signs_off_testing" data-auto-submit :label="'Signs off testing: '.$member->name" />
                                @else
                                    {{ $member->membership->signs_off_testing ? 'Yes' : 'No' }}
                                @endif
                            </td>
                            @if ($canManage)
                                <td data-label="Two-factor" class="px-4 py-3">
                                    @if ($member->hasEnabledTwoFactorAuthentication())
                                        <span class="inline-flex items-center gap-1.5"><span aria-hidden="true"><x-lifna::status-dot tone="success" size="sm" :pulse="false" /></span>On</span>
                                    @else
                                        <span class="inline-flex items-center gap-1.5 text-fg-muted" data-no-two-factor><span aria-hidden="true"><x-lifna::status-dot tone="neutral" size="sm" :pulse="false" /></span>Off</span>
                                    @endif
                                </td>
                            @endif
                            <td data-label="" class="px-4 py-3 text-right">
                                @if ($canEdit)
                                    <form method="POST" action="{{ route('members.destroy', $member) }}" data-confirm="{{ $isMe ? 'Leave this team? You will lose access to its repositories and tasks.' : 'Remove '.$member->name.' from '.$organisation->name.'? They lose access to its repositories and tasks. Their past work stays.' }}">
                                        @csrf
                                        @method('DELETE')
                                        @if ($isMe)
                                            <x-lifna::button size="sm" variant="ghost" icon="lucide:log-out">Leave</x-lifna::button>
                                        @else
                                            <x-lifna::button size="sm" variant="ghost" icon="lucide:user-minus" aria-label="Remove {{ $member->name }}">Remove</x-lifna::button>
                                        @endif
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
            <p class="mt-2 text-xs text-fg-muted">Approvers can approve a plan before code is written and record test results. To let someone record test results (UAT) but not approve plans, turn on only Signs off testing. Owners and admins can always do both.@if ($canManage) Agencies often invite client contacts as reviewers and make them approvers, so they can approve plans on their own repositories.@endif</p>
            @if ($canManage)
                <noscript><x-lifna::button form="approvers-form" variant="secondary" size="sm" class="mt-2">Save approvers</x-lifna::button> <x-lifna::button form="testers-form" variant="secondary" size="sm" class="mt-2">Save testers</x-lifna::button></noscript>
            @endif
        </section>

        @if ($myRole === \App\Enums\OrganisationRole::Owner && ! $organisation->personal)
            <x-lifna::settings-section title="Require two-factor sign-in" :description="'Everyone in '.$organisation->name.' must turn on two-factor before they can open a task: a code from an authenticator app as well as their password or GitHub.'" data-two-factor-requirement>
                <div class="p-4 sm:p-5">
                @if ($organisation->requiresTwoFactor())
                    <p class="text-sm text-fg-muted">Required since {{ $organisation->two_factor_required_at->toFormattedDayDateString() }}. Members who haven't set it up are asked to before they can carry on.</p>
                    <form method="POST" action="{{ route('settings.two-factor-requirement') }}" class="mt-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="required" value="0">
                        <x-lifna::button variant="secondary" icon="lucide:shield-off">Stop requiring it</x-lifna::button>
                    </form>
                @elseif (auth()->user()->hasEnabledTwoFactorAuthentication())
                    @php $without = $members->reject(fn ($m) => $m->hasEnabledTwoFactorAuthentication())->count(); @endphp
                    <p class="text-sm text-fg-muted">{{ $without === 0 ? 'Everyone already uses it.' : $without.' '.str('member')->plural($without).' will be asked to turn it on next time they open Pilot.' }}</p>
                    <form method="POST" action="{{ route('settings.two-factor-requirement') }}" class="mt-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="required" value="1">
                        <x-lifna::button icon="lucide:shield-check">Require two-factor authentication</x-lifna::button>
                    </form>
                @else
                    <p class="text-sm text-fg-muted"><a href="{{ route('settings.two-factor.setup') }}" class="font-medium text-accent-fg hover:text-fg">Set it up for yourself first</a>, so you can't be locked out.</p>
                @endif
                </div>
            </x-lifna::settings-section>
        @endif

        <x-lifna::card :level="2" title="What each role can do">
            <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[8rem_1fr]">
                @foreach ($roles as $option)
                    <dt class="font-medium text-fg">{{ $option->label() }}</dt>
                    <dd class="text-fg-muted">{{ $option->description() }}</dd>
                @endforeach
            </dl>
        </x-lifna::card>

        @unless ($organisation->personal)
            <x-lifna::card :level="2" title="Leave team" subtitle="You'll lose access to its repositories and tasks. Your past work stays.">
                <form method="POST" action="{{ route('members.destroy', auth()->user()) }}" data-confirm="Leave this team?">
                    @csrf
                    @method('DELETE')
                    <x-lifna::button variant="secondary" icon="lucide:log-out">Leave {{ $organisation->name }}</x-lifna::button>
                </form>
            </x-lifna::card>
        @endunless
    </div>
</x-settings-page>
