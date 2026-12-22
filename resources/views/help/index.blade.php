<x-layouts.app title="Help">
    <x-lifna::page-header title="Help" subtitle="Guides to every part of Pilot" />

    <div class="max-w-3xl">
        <form method="GET" action="{{ route('help.index') }}" role="search" aria-label="Search the guides">
            <x-lifna::search-input name="q" label="Search the guides" :value="$query" maxlength="100" />
        </form>

        @if ($query !== '')
            <p class="mt-3 text-sm text-fg-muted" role="status">
                {{ trans_choice('{0} No guide mentions|{1} :count guide mentions|[2,*] :count guides mention', array_sum(array_map('count', $groups))) }} “{{ $query }}”.
                <a href="{{ route('help.index') }}" class="font-medium text-accent-fg hover:text-fg">Show every guide</a>
            </p>
        @endif

        @foreach ($groups as $group => $guides)
            <section class="mt-6" aria-labelledby="help-group-{{ $loop->index }}">
                <h2 id="help-group-{{ $loop->index }}" class="mb-2 text-sm font-semibold text-fg">{{ $group }}</h2>
                <ul class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                    @foreach ($guides as $slug => $guide)
                        <li>
                            <a href="{{ route('help.show', $slug) }}" class="flex items-center gap-3 px-4 py-3 transition-colors hover:bg-subtle">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-medium text-fg">{{ $guide['title'] }}</span>
                                    <span class="mt-0.5 block text-sm text-fg-muted">{{ $guide['summary'] }}</span>
                                </span>
                                <iconify-icon icon="lucide:chevron-right" class="flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>

    @php
        // A named operator, such as Lifna on pilot.lifna.io, runs support itself. Only an unnamed self-hosted install sends people to whoever runs it.
        $stuckSubtitle = match (true) {
            $supportAvailable && $supportOperator !== null => "Send the {$supportOperator} support team a message and we'll reply by email.",
            $supportAvailable => 'Send us a message and we\'ll reply by email.',
            $supportOperator !== null => "{$supportOperator} support can't take messages from Pilot just yet.",
            default => 'Ask whoever runs this Pilot installation for help.',
        };
    @endphp
    <section class="mt-8 max-w-3xl border-t border-line pt-6" aria-labelledby="help-stuck">
        <h2 id="help-stuck" class="text-sm font-semibold text-fg">Still stuck?</h2>
        <p class="mb-3 mt-1 text-sm text-fg-muted">{{ $stuckSubtitle }}</p>
        @if ($supportAvailable)
            <x-lifna::button :href="route('support.create')" icon="lucide:mail">{{ $supportOperator ? "Contact {$supportOperator} support" : 'Contact support' }}</x-lifna::button>
        @elseif ($supportOperator)
            <p class="text-sm text-fg-muted">Please try again later. The guides above cover most questions in the meantime.</p>
        @else
            <p class="text-sm text-fg-muted">This installation hasn't set up a support address yet. Your team's owner or admin will know who runs it.</p>
        @endif
    </section>
</x-layouts.app>
