<x-layouts.app title="Billing · Super admin" admin="billing">
    <x-lifna::page-header title="Billing" subtitle="Income from the Team plan, and the free plans and discounts super admins have granted" />

    @include('admin.partials.income', ['income' => $income])

    <x-lifna::card :level="2" padding="p-0" title="Free plans and discounts" subtitle="Granted from a team's page. Each grant and its removal is in that team's audit trail.">
        @if ($grants->isEmpty())
            <div class="px-5 pb-5"><x-lifna::empty-state icon="lucide:badge-percent" title="Nothing granted" description="Open a team to give it a free plan or a discount." /></div>
        @else
            <ul class="divide-y divide-line border-t border-line" data-admin-grants>
                @foreach ($grants as $team)
                    <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-5 py-2.5 text-sm">
                        <a href="{{ route('admin.teams.show', $team) }}" class="text-fg hover:underline">{{ $team->name }}</a>
                        <span class="text-fg-muted">
                            @if ($team->hasFreePlan())Free plan{{ $team->free_plan_ends_at ? ' until '.$team->free_plan_ends_at->format('j M Y') : ', no end date' }}@endif
                            @if ($team->discount_percent){{ $team->hasFreePlan() ? ' · ' : '' }}{{ $team->discount_percent }}% off{{ $team->discount_months ? ' for '.$team->discount_months.' months' : '' }}@endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-lifna::card>
</x-layouts.app>
