<x-lifna::card padding="p-0" title="Support requests" subtitle="Sent from the Contact support form. Counts only; the messages go to the support email.">
    <div class="flex items-baseline gap-6 border-t border-slate-100 px-5 py-4">
        <div>
            <p class="text-xs text-slate-500">This month</p>
            <p class="mt-0.5 text-2xl font-semibold tabular-nums text-slate-900" data-support="month">{{ number_format($support['month']) }}</p>
        </div>
        <div>
            <p class="text-xs text-slate-500">Last month</p>
            <p class="mt-0.5 text-lg font-medium tabular-nums text-slate-900" data-support="last-month">{{ number_format($support['last_month']) }}</p>
        </div>
        <div>
            <p class="text-xs text-slate-500">All time</p>
            <p class="mt-0.5 text-lg font-medium tabular-nums text-slate-900" data-support="total">{{ number_format($support['total']) }}</p>
        </div>
    </div>

    @if ($support['not_emailed'] > 0)
        <div class="px-5 pb-4">
            <x-lifna::alert tone="warning" icon="lucide:mail-x" data-support="not-emailed">
                {{ trans_choice(':count request couldn\'t be emailed and never reached the support inbox.|:count requests couldn\'t be emailed and never reached the support inbox.', $support['not_emailed']) }} Check the mail settings.
            </x-lifna::alert>
        </div>
    @endif

    @if ($support['topics']->isNotEmpty())
        <ul class="divide-y divide-slate-100 border-t border-slate-100">
            @foreach ($support['topics'] as $topic)
                <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                    <span class="truncate text-slate-700">{{ $topic['label'] }}</span>
                    <span class="font-medium tabular-nums text-slate-900">{{ number_format($topic['total']) }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</x-lifna::card>
