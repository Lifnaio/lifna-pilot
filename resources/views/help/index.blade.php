<x-layouts.app title="Help and support">
    <x-lifna::page-header title="Help and support" subtitle="Guides to each part of Pilot, and a way to reach us when you're stuck." icon="lucide:life-buoy" />

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($guides as $slug => $guide)
            <a href="{{ route('help.show', $slug) }}" class="group flex gap-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm transition-colors hover:border-purple-200 hover:bg-purple-50/40">
                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-50 text-purple-700 ring-1 ring-purple-100">
                    <iconify-icon icon="{{ $guide['icon'] }}" class="text-lg"></iconify-icon>
                </span>
                <span class="min-w-0">
                    <span class="block text-sm font-semibold text-slate-900 group-hover:text-purple-800">{{ $guide['title'] }}</span>
                    <span class="mt-1 block text-sm text-slate-600">{{ $guide['summary'] }}</span>
                </span>
            </a>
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
    <x-lifna::card class="mt-6" title="Still stuck?" :subtitle="$stuckSubtitle">
        @if ($supportAvailable)
            <x-lifna::button :href="route('support.create')" icon="lucide:mail">{{ $supportOperator ? "Contact {$supportOperator} support" : 'Contact support' }}</x-lifna::button>
        @elseif ($supportOperator)
            <p class="text-sm text-slate-600">Please try again later. The guides above cover most questions in the meantime.</p>
        @else
            <p class="text-sm text-slate-600">This installation hasn't set up a support address yet. Your team's owner or admin will know who runs it.</p>
        @endif
    </x-lifna::card>
</x-layouts.app>
