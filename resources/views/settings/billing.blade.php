<x-settings-page current="billing" title="Plan and billing" :subtitle="$organisation->name">

    @php
        $money = fn (int|float $pounds) => '£'.number_format($pounds, floor($pounds) == $pounds ? 0 : 2);
        $seats = max(1, $paidSeats);
        $payNow = $launchOffer?->seatPrice() ?? $seatPrice;
    @endphp

    <div class="space-y-6">
        @if ($justSubscribed && ! $onTeamPlan)
            <x-lifna::alert tone="info" title="Payment received">Stripe is confirming your plan. Refresh in a few seconds and the Team plan will show here.</x-lifna::alert>
        @endif

        @if ($subscription?->pastDue())
            <x-lifna::alert tone="warning" title="Your last payment failed">
                Stripe will try again over the next few days and your team keeps the Team plan meanwhile. Update your card to avoid moving back to Starter.
            </x-lifna::alert>
        @endif

        @if ($freePlan)
            <x-lifna::card :level="2" title="Team plan" subtitle="Unlimited active repositories and tasks. Reviewers and viewers stay free.">
                <div class="flex flex-wrap items-center gap-3">
                    <x-lifna::badge tone="success" icon="lucide:gift">Free</x-lifna::badge>
                    <p class="text-sm text-fg-muted" data-plan-summary>
                        Your team has the Team plan at no charge{{ $organisation->free_plan_ends_at ? ' until '.$organisation->free_plan_ends_at->format('j F Y') : '' }}. There is nothing to pay and no card to add.
                    </p>
                </div>
                @if ($organisation->free_plan_ends_at)
                    <p class="mt-3 text-sm text-fg-muted">After that, choose a Team plan here to keep the limits lifted. If you don't, Starter applies to new work and nothing is deleted.</p>
                @endif
            </x-lifna::card>
        @elseif ($onTeamPlan)
            <x-lifna::card :level="2" title="Team plan" subtitle="Unlimited active repositories and tasks. Reviewers and viewers stay free.">
                <div class="flex flex-wrap items-center gap-3">
                    <x-lifna::badge tone="success" icon="lucide:check">Active</x-lifna::badge>
                    <p class="text-sm text-fg-muted" data-plan-summary>
                        {{ $subscription->quantity }} {{ \Illuminate\Support\Str::plural('seat', $subscription->quantity) }}
                        at {{ $money($yearly ? $seatPrice['yearly'] : $seatPrice['monthly']) }} a seat a month, paid {{ $yearly ? 'yearly' : 'monthly' }}.
                    </p>
                </div>
                @if ($launchPriceEnds)
                    <p class="mt-3 text-sm text-fg-muted" data-discount>Your introductory price takes {{ $organisation->discount_percent }}% off that until {{ $launchPriceEnds->format('j F Y') }}. Your invoices show the discount.</p>
                @elseif ($organisation->hasDiscount() && ! $hasLaunchPrice)
                    <p class="mt-3 text-sm text-fg-muted" data-discount>Includes {{ $organisation->discount_percent }}% off{{ $organisation->discount_months ? ' for your first '.trans_choice(':count month|:count months', $organisation->discount_months) : '' }}. Your invoices show the discount.</p>
                @endif
                @if ($subscription->onGracePeriod())
                    <p class="mt-3 text-sm text-warning-fg">Cancelled. The Team plan ends on {{ $subscription->ends_at->format('j F Y') }}, then this team moves to Starter. Nothing is deleted.</p>
                @endif
                @if ($subscription->quantity !== $seats)
                    <p class="mt-3 text-sm text-fg-muted">Seats are updating to {{ $seats }} to match your members.</p>
                @endif
                <form method="POST" action="{{ route('settings.billing.portal') }}" class="mt-5">
                    @csrf
                    <x-lifna::button variant="secondary" icon="lucide:external-link">Manage cards, invoices and plan</x-lifna::button>
                </form>
                <p class="mt-2 text-xs text-fg-muted">Opens Stripe, where you can change your card, download invoices, add a VAT number, switch between monthly and yearly, or cancel.</p>
            </x-lifna::card>
        @else
            <x-lifna::card :level="2" title="Starter" subtitle="The free plan. Choose a Team plan below to remove these limits. Nothing is lost either way.">
                @if ($overLimits)
                    <x-lifna::alert tone="info" class="mb-5" title="Everything you already have keeps working">
                        This team has {{ implode(' and ', $overLimits) }}, from before paid plans started. Nothing is switched off or removed, but you can't add more of these until you're within Starter or on the Team plan.
                    </x-lifna::alert>
                @endif
                <div class="space-y-4">
                    <x-lifna::usage-meter label="Active repositories" :used="$usage['active_repositories']['used']" :quota="$usage['active_repositories']['limit']" unit="" :decimals="0" />
                    <x-lifna::usage-meter label="Owners, admins and developers (including invitations)" :used="$usage['paid_seats']['used']" :quota="$usage['paid_seats']['limit']" unit="" :decimals="0" />
                    <x-lifna::usage-meter label="Tasks this month" :used="$usage['tasks']['used']" :quota="$usage['tasks']['limit']" unit="" :decimals="0" />
                </div>
            </x-lifna::card>

            @if ($organisation->hasDiscount())
                <x-lifna::alert tone="info" :title="$organisation->discount_percent.'% off'" data-discount>
                    Your team has {{ $organisation->discount_percent }}% off the Team plan{{ $organisation->discount_months ? ' for the first '.trans_choice(':count month|:count months', $organisation->discount_months) : '' }}. Checkout and your invoices show it; the prices below are before the discount.
                </x-lifna::alert>
            @endif

            @if ($launchOffer)
                <x-lifna::alert tone="info" title="Introductory price" data-launch-offer>
                    Choose the Team plan by {{ $launchOffer->endsOn()->format('j F Y') }} and pay {{ $launchOffer->percent() }}% less for your first {{ $launchOffer->months() }} months. Checkout adds it for you.
                </x-lifna::alert>
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['monthly' => 'Monthly', 'yearly' => 'Yearly'] as $interval => $label)
                    <x-lifna::card padding="p-0">
                        <div class="flex h-full flex-col p-5">
                            <div class="flex items-center justify-between">
                                <h2 class="text-base font-semibold text-fg">Team, paid {{ strtolower($label) }}</h2>
                                @if ($interval === 'yearly')
                                    <x-lifna::badge tone="purple">Save 20%</x-lifna::badge>
                                @endif
                            </div>
                            <p class="mt-2 text-3xl font-semibold tabular-nums text-fg">{{ $money($payNow[$interval]) }}<span class="text-sm font-normal text-fg-muted"> a seat a month</span></p>
                            @if ($launchOffer)
                                <p class="mt-1 text-sm text-fg-muted">For your first {{ $launchOffer->months() }} months, then {{ $money($seatPrice[$interval]) }} a seat a month.</p>
                            @endif
                            <p class="mt-1 text-sm text-fg-muted" data-estimate="{{ $interval }}">
                                For your {{ $seats }} {{ \Illuminate\Support\Str::plural('seat', $seats) }}:
                                {{ $interval === 'yearly' ? $money($payNow['yearly'] * 12 * $seats).($launchOffer ? ' for the first year' : ' a year') : $money($payNow['monthly'] * $seats).' a month' }}, plus VAT where it applies.
                            </p>
                            <form method="POST" action="{{ route('settings.billing.checkout') }}" class="mt-auto pt-5">
                                @csrf
                                <input type="hidden" name="interval" value="{{ $interval }}">
                                <x-lifna::button :variant="$interval === 'yearly' ? 'primary' : 'secondary'" icon="lucide:credit-card" class="w-full justify-center">Choose {{ strtolower($label) }}</x-lifna::button>
                            </form>
                        </div>
                    </x-lifna::card>
                @endforeach
            </div>
        @endif

        <x-lifna::card :level="2" title="How billing works">
            <ul class="space-y-3 text-sm text-fg-muted">
                <li class="flex gap-3"><iconify-icon icon="lucide:users" class="mt-0.5 text-base text-fg-subtle"></iconify-icon><span><strong class="font-semibold text-fg">You pay for the people who do the work.</strong> Owners, admins and developers are seats. Reviewers and viewers are free, so clients can approve plans and sign off UAT at no cost.</span></li>
                <li class="flex gap-3"><iconify-icon icon="lucide:refresh-cw" class="mt-0.5 text-base text-fg-subtle"></iconify-icon><span><strong class="font-semibold text-fg">Seats follow your members.</strong> Adding or removing someone changes the seat count straight away, and Stripe adjusts your next invoice for the part of the month used.</span></li>
                <li class="flex gap-3"><iconify-icon icon="lucide:bot" class="mt-0.5 text-base text-fg-subtle"></iconify-icon><span><strong class="font-semibold text-fg">AI is billed by Anthropic, not by Pilot.</strong> Your team uses its own Anthropic key, so you pay Anthropic's prices with no mark-up. A simple ticket usually costs well under £1. See every task's cost under <a href="{{ route('reports.spend') }}" class="font-medium text-accent-fg hover:underline">Usage and spend</a>.</span></li>
                <li class="flex gap-3"><iconify-icon icon="lucide:shield-check" class="mt-0.5 text-base text-fg-subtle"></iconify-icon><span><strong class="font-semibold text-fg">Card details stay with Stripe.</strong> Pilot never sees or stores them. If a plan ends, your repositories and tasks are kept and the Starter limits apply to new work.</span></li>
            </ul>
        </x-lifna::card>
    </div>
</x-settings-page>
