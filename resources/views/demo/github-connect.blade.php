{{-- Stands in for GitHub's own install and authorise pages, so connecting can be walked through from start to finish. --}}
<x-layouts.app title="Simulated GitHub">
    <x-lifna::page-header title="Simulated GitHub" :subtitle="$accounts ? 'On GitHub you choose where to install the Pilot app' : 'On GitHub you confirm that this account is yours'" />

    <x-lifna::card :level="2" class="max-w-2xl" :title="$accounts ? 'Install Lifna Pilot' : 'Authorise Lifna Pilot'" data-simulated-github>
        <x-slot:actions><x-lifna::brand-logo brand="github" size="lg" /></x-slot:actions>
        @if ($accounts)
            <ul class="divide-y divide-line text-sm">
                @foreach ($accounts as $account)
                    <li class="flex flex-wrap items-center gap-3 py-3 first:pt-0 last:pb-0">
                        <div class="min-w-0 flex-[1_1_12rem]">
                            <p class="font-medium text-fg">{{ $account['login'] }}</p>
                            <p class="break-words text-xs text-fg-muted">{{ implode(', ', $account['repositories']) }}</p>
                        </div>
                        <x-lifna::button :href="$account['url']" size="sm" data-no-prefetch>Install on {{ $account['login'] }}</x-lifna::button>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="text-sm text-fg-muted">Pilot would like to confirm that you are <span class="font-mono text-fg">{{ $login }}</span>.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <x-lifna::button :href="$approve" data-no-prefetch>Authorise</x-lifna::button>
                <x-lifna::button :href="$cancel" variant="secondary" data-no-prefetch>Cancel</x-lifna::button>
            </div>
        @endif
    </x-lifna::card>
    <p class="mt-3 max-w-2xl text-xs text-fg-muted">Nothing here reaches GitHub. Passing this step shows how Pilot behaves, not that the real connection works.</p>
</x-layouts.app>
