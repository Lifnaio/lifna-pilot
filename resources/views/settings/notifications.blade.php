<x-settings-page current="notifications" title="Notifications" subtitle="Yours, in every team you belong to.">
    <div class="space-y-6">
        <section aria-labelledby="in-pilot" class="rounded-card border border-line bg-surface px-5 py-4 shadow-surface">
            <h2 id="in-pilot" class="text-sm font-semibold text-fg">In Pilot</h2>
            <p class="mt-1 text-sm text-fg-muted">The bell in the header lists every task waiting on you. Only things you can act on appear there, never general activity. It is worked out from the tasks themselves, so an item clears as soon as you act on it, here or by email.</p>
        </section>
        @include('settings.partials.email-preferences')
    </div>
</x-settings-page>
