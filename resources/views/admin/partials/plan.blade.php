@php
    $freePlanEnded = $organisation->free_plan_granted_at !== null && ! $organisation->hasFreePlan();
    $paying = $subscription !== null && ! $subscription->onGracePeriod();
@endphp

<x-lifna::card :level="2" title="Plan" subtitle="Give this {{ $organisation->personal ? 'workspace' : 'team' }} the Team plan for free, or a discount on what it pays." data-plan-card>
    <dl class="-my-1 space-y-2 text-sm">
        <div class="flex items-center justify-between gap-3">
            <dt class="text-fg-muted">Plan</dt>
            <dd data-plan-state>
                @if ($organisation->hasFreePlan())
                    <x-lifna::badge tone="success" icon="lucide:gift">Team, free{{ $organisation->free_plan_ends_at ? ' until '.$organisation->free_plan_ends_at->format('j M Y') : '' }}</x-lifna::badge>
                @elseif ($subscription)
                    <x-lifna::badge tone="purple">Team, {{ $subscription->quantity }} paid {{ str('seat')->plural($subscription->quantity) }}{{ $subscription->onGracePeriod() ? ', ends '.$subscription->ends_at->format('j M Y') : '' }}</x-lifna::badge>
                @elseif ($organisation->onGenericTrial())
                    <x-lifna::badge tone="info" icon="lucide:gift">Team trial until {{ $organisation->trial_ends_at->format('j M Y') }}</x-lifna::badge>
                @else
                    <x-lifna::badge tone="neutral">Starter{{ $freePlanEnded ? ', free plan ended '.$organisation->free_plan_ends_at->format('j M Y') : '' }}</x-lifna::badge>
                @endif
            </dd>
        </div>
        <div class="flex items-center justify-between gap-3">
            <dt class="text-fg-muted">Discount</dt>
            <dd data-discount-state>
                @if ($organisation->hasDiscount())
                    <x-lifna::badge tone="info" icon="lucide:percent">{{ $organisation->discount_percent }}% off {{ $organisation->discount_months ? 'for '.trans_choice(':count month|:count months', $organisation->discount_months) : 'for as long as it pays' }}</x-lifna::badge>
                @else
                    <x-lifna::badge tone="neutral">None</x-lifna::badge>
                @endif
            </dd>
        </div>
        @if ($organisation->plan_note)
            <div class="flex items-start justify-between gap-3">
                <dt class="text-fg-muted">Note</dt>
                <dd class="text-right text-fg-muted">{{ $organisation->plan_note }}</dd>
            </div>
        @endif
    </dl>

    <div class="mt-5 space-y-5 border-t border-line pt-5">
        <div>
            <p class="text-sm font-medium text-fg">Free Team plan</p>
            @if ($organisation->hasFreePlan())
                <p class="mt-1 text-sm text-fg-muted">No card or Stripe account is involved. Ending it moves the team back to Starter limits for new work; nothing is deleted.</p>
                <form method="POST" action="{{ route('admin.teams.free-plan.destroy', $organisation) }}" class="mt-3" data-confirm="End the free plan for {{ $organisation->name }}?">
                    @csrf
                    @method('DELETE')
                    <x-lifna::button variant="secondary" size="sm" icon="lucide:circle-stop">End free plan</x-lifna::button>
                </form>
            @elseif ($paying)
                <p class="mt-1 text-sm text-fg-muted">This team pays through Stripe. Cancel its plan in Stripe first, or give it a 100% discount below.</p>
            @else
                <p class="mt-1 text-sm text-fg-muted">Lifts the Starter limits with no card or Stripe account. Leave the date empty for no end.</p>
                <form method="POST" action="{{ route('admin.teams.free-plan', $organisation) }}" class="mt-3 space-y-3">
                    @csrf
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <x-lifna::label for="ends_on">Free until (optional)</x-lifna::label>
                            <x-lifna::input type="date" id="ends_on" name="ends_on" :value="old('ends_on')" :min="now()->addDay()->toDateString()" :invalid="$errors->has('ends_on')" />
                            <x-lifna::field-error :messages="$errors->get('ends_on')" />
                        </div>
                        <div>
                            <x-lifna::label for="free_note">Note (optional)</x-lifna::label>
                            <x-lifna::input id="free_note" name="note" maxlength="255" placeholder="Why, for example a partner agency" />
                        </div>
                    </div>
                    <x-lifna::field-error :messages="[...$errors->get('free_plan'), ...$errors->get('plan')]" />
                    <x-lifna::button size="sm" icon="lucide:gift">Give the Team plan free</x-lifna::button>
                </form>
            @endif
        </div>

        <div class="border-t border-line pt-5">
            <p class="text-sm font-medium text-fg">Discount</p>
            <p class="mt-1 text-sm text-fg-muted">
                A Stripe coupon for this team only, so invoices and VAT show it.
                {{ $subscription ? 'It applies from the next invoice.' : 'It applies when the team chooses a Team plan.' }}
                {{ $organisation->hasDiscount() ? 'A new discount replaces the current one.' : '' }}
            </p>
            <form method="POST" action="{{ route('admin.teams.discount', $organisation) }}" class="mt-3 space-y-3">
                @csrf
                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <x-lifna::label for="percent">Percent off</x-lifna::label>
                        <x-lifna::input type="number" id="percent" name="percent" min="1" max="100" required :value="old('percent')" :invalid="$errors->has('percent')" />
                        <x-lifna::field-error :messages="$errors->get('percent')" />
                    </div>
                    <div>
                        <x-lifna::label for="months">Months</x-lifna::label>
                        <x-lifna::input type="number" id="months" name="months" min="1" max="36" :value="old('months')" placeholder="Always" :invalid="$errors->has('months')" />
                        <x-lifna::field-error :messages="$errors->get('months')" />
                    </div>
                    <div>
                        <x-lifna::label for="discount_note">Note (optional)</x-lifna::label>
                        <x-lifna::input id="discount_note" name="note" maxlength="255" />
                    </div>
                </div>
                <x-lifna::field-error :messages="$errors->get('discount')" />
                <div class="flex flex-wrap gap-2">
                    <x-lifna::button size="sm" icon="lucide:percent">{{ $organisation->hasDiscount() ? 'Replace discount' : 'Give discount' }}</x-lifna::button>
                </div>
            </form>
            @if ($organisation->hasDiscount())
                <form method="POST" action="{{ route('admin.teams.discount.destroy', $organisation) }}" class="mt-2" data-confirm="Remove the discount for {{ $organisation->name }}?">
                    @csrf
                    @method('DELETE')
                    <x-lifna::button variant="secondary" size="sm" icon="lucide:x">Remove discount</x-lifna::button>
                </form>
            @endif
        </div>
    </div>
</x-lifna::card>
