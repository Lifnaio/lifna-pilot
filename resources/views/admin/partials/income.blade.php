@if ($income === null)
    <x-lifna::card :level="2" class="mb-6" title="Income" subtitle="Team plan payments from teams.">
        <x-lifna::empty-state icon="lucide:receipt" title="Billing is off on this installation" description="Income appears here once billing is turned on and teams pay for the Team plan." />
    </x-lifna::card>
@else
    @php($money = fn (float $v) => \Laravel\Cashier\Cashier::formatAmount((int) round($v * 100), $income['currency']))
    <x-lifna::chart-panel class="mb-6" title="Income" subtitle="Team plan payments, after VAT" icon="lucide:receipt">
        <x-lifna::chart :level="2" type="bar" title="Received this month" :value="$money($income['received'])"
            :stats="[['label' => 'Expected by '.$income['month_end']->format('j F'), 'value' => $money($income['expected'])]]"
            :labels="array_column($income['monthly'], 'label')"
            :series="[['label' => 'Received', 'values' => array_column($income['monthly'], 'amount'), 'tone' => 'ink']]"
            :format="$money" description="Income received in each of the last six months" data-income="received" />

        <div class="bg-surface px-4 py-3.5">
            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 text-sm">
                @foreach ([
                    ['Monthly recurring revenue', $money($income['mrr']), 'mrr'],
                    ['Paying teams', number_format($income['paying_teams']), 'paying-teams'],
                    ['Paid seats', number_format($income['seats']), 'seats'],
                    ['Renewals due this month', number_format($income['renewals_due']), 'renewals-due'],
                    ['Cancelling at period end', number_format($income['cancelling']), 'cancelling'],
                    ['Plans ended this month', number_format($income['ended_this_month']), 'ended'],
                    ['Free Team plans', number_format($income['free_teams']), 'free-teams'],
                    ['Teams with a discount', number_format($income['discounted_teams']), 'discounted-teams'],
                ] as [$label, $value, $key])
                    <div>
                        <dt class="text-fg-muted">{{ $label }}</dt>
                        <dd class="mt-0.5 text-lg font-medium tabular-nums text-fg" data-income="{{ $key }}">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>

        <x-slot:footer>
            <span>{{ $money($income['tax']) }} VAT collected this month on top.</span>
            <span>Expected adds renewals due before the month ends. Recurring revenue uses the seat prices in Pilot's configuration, less discounts given here; Stripe has the full record.</span>
        </x-slot:footer>
    </x-lifna::chart-panel>
@endif

