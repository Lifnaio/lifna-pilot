<x-lifna::card :level="2" padding="p-0" title="Support requests" subtitle="Sent from the Contact support form. Counts only; the messages go to the support email.">
    <div class="flex items-baseline gap-6 border-t border-line px-5 py-4">
        <div>
            <p class="text-xs text-fg-muted">This month</p>
            <p class="mt-0.5 text-2xl font-semibold tabular-nums text-fg" data-support="month">{{ number_format($support['month']) }}</p>
        </div>
        <div>
            <p class="text-xs text-fg-muted">Last month</p>
            <p class="mt-0.5 text-lg font-medium tabular-nums text-fg" data-support="last-month">{{ number_format($support['last_month']) }}</p>
        </div>
        <div>
            <p class="text-xs text-fg-muted">All time</p>
            <p class="mt-0.5 text-lg font-medium tabular-nums text-fg" data-support="total">{{ number_format($support['total']) }}</p>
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
        <ul class="divide-y divide-line border-t border-line">
            @foreach ($support['topics'] as $topic)
                <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                    <span class="truncate text-fg-muted">{{ $topic['label'] }}</span>
                    <span class="font-medium tabular-nums text-fg">{{ number_format($topic['total']) }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</x-lifna::card>
