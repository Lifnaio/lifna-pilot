<x-monitoring.page title="Monitoring" :pageTitle="$category->label().' monitoring'" :subtitle="$category->description()" :current="$category->value">
    @if ($sites->isEmpty())
        <x-lifna::card padding="p-0" class="mb-8"><x-lifna::empty-state :icon="$category->icon()" title="No websites to check yet" :level="2" description="Link a repository to its hosting and its website appears here." /></x-lifna::card>
    @else
        <section class="mb-8" aria-labelledby="checks">
            <x-monitoring.heading id="checks" title="Checks" note="Choose a result to see what the check collected, or why it isn't reporting." />
            <x-monitoring.matrix :category="$category" :capabilities="$capabilities" :sites="$sites" />
        </section>
    @endif
    <section class="mb-8" aria-labelledby="open-findings">
        <x-monitoring.heading id="open-findings" title="Open findings" :count="$findings->count()">
            <a href="{{ route('monitoring.findings', ['category' => $category->value, 'status' => 'all']) }}" class="font-medium text-fg underline underline-offset-2">Include finished ones</a>
        </x-monitoring.heading>
        @if ($findings->isEmpty())
            <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No open findings from the checks that are reporting.</p>
        @else
            <x-monitoring.finding-list :findings="$findings" :caption="'Open '.strtolower($category->label()).' findings'" />
        @endif
    </section>
    <x-monitoring.notes :capabilities="$capabilities" />
</x-monitoring.page>
