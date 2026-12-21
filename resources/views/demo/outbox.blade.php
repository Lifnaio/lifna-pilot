<x-layouts.app title="Your email">
    <x-lifna::page-header title="Your email" subtitle="In this demonstration environment nothing is emailed. Messages Pilot would have sent you land here." :breadcrumbs="[['label' => 'Demonstration guide', 'url' => route('demo.guide')], ['label' => 'Your email']]" />

    <div class="max-w-3xl space-y-3">
        @forelse ($messages as $message)
            <details class="rounded-card border border-line bg-surface" @if ($open === $message['id'] || $loop->first) open @endif>
                <summary class="flex cursor-pointer flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                    <span class="font-medium text-fg">{{ $message['subject'] }}</span>
                    <time class="text-xs text-fg-muted" datetime="{{ $message['sent_at'] }}">{{ \Illuminate\Support\Carbon::parse($message['sent_at'])->diffForHumans() }}</time>
                </summary>
                <div class="border-t border-line px-4 py-3">
                    <p class="text-xs text-fg-muted">To {{ implode(', ', $message['to']) }}</p>
                    <pre class="mt-3 whitespace-pre-wrap break-words font-sans text-sm text-fg">{{ $message['text'] }}</pre>
                </div>
            </details>
        @empty
            <x-lifna::empty-state icon="lucide:inbox" title="No email yet" description="When Pilot needs you, for example to approve a plan or test a change, the email it would send appears here." />
        @endforelse
    </div>
</x-layouts.app>
