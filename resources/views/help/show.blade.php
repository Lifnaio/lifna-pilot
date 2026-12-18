<x-layouts.app :title="$guide['title']">
    <x-lifna::page-header :title="$guide['title']" :subtitle="$guide['summary']" :icon="$guide['icon']"
        :breadcrumbs="[['label' => 'Help and support', 'url' => route('help.index')], ['label' => $guide['title']]]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_14rem]">
        <x-lifna::card padding="p-6 sm:p-8">
            {{-- Guides are plain HTML, so these variants style them without a typography plugin. --}}
            <article data-help-guide="{{ $slug }}" class="space-y-4 text-sm leading-6 text-fg-muted
                [&_a]:font-medium [&_a]:text-accent-fg [&_a:hover]:underline
                [&_code]:rounded [&_code]:bg-subtle [&_code]:px-1 [&_code]:py-0.5 [&_code]:text-[0.8125rem] [&_code]:text-fg
                [&_dd]:mt-1 [&_dl]:space-y-3 [&_dt]:font-medium [&_dt]:text-fg
                [&_h2]:pt-4 [&_h2]:text-base [&_h2]:font-semibold [&_h2]:text-fg [&_h2:first-child]:pt-0
                [&_ol]:list-decimal [&_ol]:space-y-1.5 [&_ol]:pl-5 [&_strong]:font-semibold [&_strong]:text-fg
                [&_ul]:list-disc [&_ul]:space-y-1.5 [&_ul]:pl-5">
                @include('help.guides.'.$slug)
            </article>
        </x-lifna::card>

        <aside class="space-y-4">
            <nav aria-label="Guides" class="rounded-card border border-line bg-surface p-2 shadow-surface">
                @foreach ($guides as $other => $item)
                    <a href="{{ route('help.show', $other) }}" @if ($other === $slug) aria-current="page" @endif @class([
                        'flex items-start gap-2 rounded-control px-3 py-2 text-sm transition-colors',
                        'bg-accent-soft font-medium text-accent-fg' => $other === $slug,
                        'text-fg-muted hover:bg-subtle' => $other !== $slug,
                    ])>
                        <iconify-icon icon="{{ $item['icon'] }}" class="mt-0.5 flex-shrink-0 text-fg-subtle"></iconify-icon>
                        <span class="min-w-0">{{ $item['title'] }}</span>
                    </a>
                @endforeach
            </nav>
            @if ($supportAvailable)
                <div class="rounded-card border border-line bg-surface p-4 text-sm shadow-surface">
                    <p class="font-medium text-fg">Didn't find your answer?</p>
                    <p class="mt-1 text-fg-muted">{{ $supportOperator ? "Send the {$supportOperator} support team" : 'Send us' }} a message and we'll reply by email.</p>
                    <x-lifna::button class="mt-3" size="sm" variant="secondary" :href="route('support.create', ['from' => url()->current()])" icon="lucide:mail">{{ $supportOperator ? "Contact {$supportOperator} support" : 'Contact support' }}</x-lifna::button>
                </div>
            @endif
        </aside>
    </div>
</x-layouts.app>
