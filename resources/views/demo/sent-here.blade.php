<x-layouts.auth title="Simulated email" heading="Simulated email" subtitle="What Pilot would have emailed after your request">
    <div class="space-y-4 text-sm" data-demo-sent>
        @forelse ($messages as $message)
            <div class="rounded-control border border-line p-3">
                <p class="font-medium text-fg">{{ $message['subject'] }}</p>
                <p class="text-xs text-fg-muted [overflow-wrap:anywhere]">To {{ implode(', ', $message['to']) }}</p>
                @include('demo.partials.message-text', ['text' => $message['text']])
            </div>
        @empty
            <p class="text-fg-muted">Nothing to show. Either the address has no account, or it is one of the shared test accounts: their email is only shown to someone signed in as them, under Your email in the demonstration guide.</p>
        @endforelse
    </div>
    <x-slot:after><x-lifna::link :href="route('login')">Back to sign in</x-lifna::link></x-slot:after>
</x-layouts.auth>
