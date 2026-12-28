@php($running = collect($releases)->firstWhere('current', true))
<x-layouts.app title="What's new" width="max-w-3xl">
    <x-lifna::page-header title="What's new" :subtitle="$feedback ? 'The release you are using, and what could come next' : 'The release you are using'">
        @if ($feedback)
            <x-slot:actions>
                <x-lifna::button :href="route('whats-new.request')" icon="lucide:lightbulb">Request a feature</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <div class="space-y-6">
        <x-lifna::card :level="2" padding="p-0" data-current-release>
            <div class="flex items-center gap-3 px-5 py-4">
                <iconify-icon icon="lucide:tag" class="flex-shrink-0 text-lg text-fg-muted" aria-hidden="true"></iconify-icon>
                <div class="min-w-0">
                    @if ($tag)
                        <h2 class="text-sm font-semibold text-fg">You are using Pilot <span class="font-mono">{{ $tag }}</span></h2>
                        @if ($running)
                            <p class="mt-0.5 text-sm text-fg-muted">Released {{ \Illuminate\Support\Carbon::parse($running['published_at'])->format('j F Y') }}</p>
                        @endif
                    @elseif ($commit && ! $checked)
                        <h2 class="text-sm font-semibold text-fg">You are using commit <span class="font-mono">{{ $commit }}</span></h2>
                        <p class="mt-0.5 text-sm text-fg-muted">{{ $feedback ? 'GitHub didn\'t answer, so Pilot can\'t tell which release this is. Try again in a few minutes.' : 'This installation isn\'t set up to look up which release that is.' }}</p>
                    @elseif ($commit)
                        <h2 class="text-sm font-semibold text-fg">You are using a build that isn't a numbered release</h2>
                        <p class="mt-0.5 text-sm text-fg-muted">Built from commit <span class="font-mono">{{ $commit }}</span></p>
                    @else
                        <h2 class="text-sm font-semibold text-fg">This installation doesn't say which release it is</h2>
                        <p class="mt-0.5 text-sm text-fg-muted">Whoever runs it can set the version.</p>
                    @endif
                </div>
            </div>
            @foreach ($releases as $release)
                <x-lifna::disclosure :framed="false" class="border-t border-line" :title="$release['tag']" :summary="\Illuminate\Support\Carbon::parse($release['published_at'])->format('j F Y')" data-release="{{ $release['tag'] }}">
                    @if ($release['current'])
                        <x-slot:aside><x-lifna::badge tone="success">In use</x-lifna::badge></x-slot:aside>
                    @endif
                    <div class="px-5 py-4 text-sm">
                        @if (filled($release['notes']))
                            <div class="pilot-prose break-words leading-6 text-fg">{!! \Illuminate\Support\Str::markdown($release['notes'], ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                        @else
                            <p class="text-fg-muted">This release has no notes.</p>
                        @endif
                        <a href="{{ $release['url'] }}" target="_blank" rel="noopener noreferrer" class="mt-3 inline-block font-medium text-accent-fg hover:underline">See {{ $release['tag'] }} on GitHub</a>
                    </div>
                </x-lifna::disclosure>
            @endforeach
        </x-lifna::card>

        @if ($requests->isNotEmpty())
            <x-lifna::card :level="2" title="Your requests" padding="p-0">
                <ul class="divide-y divide-line border-t border-line">
                    @foreach ($requests as $item)
                        <li class="flex items-start justify-between gap-3 px-5 py-3 text-sm" data-request="{{ $item->id }}">
                            <div class="min-w-0">
                                <p class="break-words font-medium text-fg">{{ $item->title }}</p>
                                <p class="mt-0.5 break-words text-fg-muted">
                                    @if ($item->status === \App\Models\FeatureRequest::ADDED)
                                        Added to the queue as <a href="{{ $repositoryUrl }}/issues/{{ $item->issue_number }}" target="_blank" rel="noopener noreferrer" class="font-medium text-accent-fg hover:underline">#{{ $item->issue_number }}</a>
                                    @elseif (filled($item->reply))
                                        {{ $item->reply }}
                                    @else
                                        Sent {{ $item->created_at->diffForHumans() }}
                                    @endif
                                </p>
                            </div>
                            @switch ($item->status)
                                @case (\App\Models\FeatureRequest::ADDED) <x-lifna::badge tone="success">Added</x-lifna::badge> @break
                                @case (\App\Models\FeatureRequest::DECLINED) <x-lifna::badge>Not planned</x-lifna::badge> @break
                                @default <x-lifna::badge tone="info">Waiting for review</x-lifna::badge>
                            @endswitch
                        </li>
                    @endforeach
                </ul>
            </x-lifna::card>
        @endif

        @if ($feedback)
            <x-lifna::card :level="2" id="features" title="Vote on features" subtitle="Vote for as many as you like. Votes help decide what is built first; nobody sees who voted." padding="p-0">
                @if ($features === null)
                    <div class="px-5 pb-5">
                        <x-lifna::alert tone="warning" title="The list couldn't be loaded">GitHub didn't answer. Try again in a few minutes.</x-lifna::alert>
                    </div>
                @elseif ($features === [])
                    <div class="px-5 pb-5">
                        <x-lifna::empty-state icon="lucide:lightbulb" title="Nothing to vote on yet" description="Features appear here when they are opened for votes. You can ask for one now." />
                    </div>
                @else
                    <ul class="divide-y divide-line border-t border-line">
                        @foreach ($features as $feature)
                            <li id="feature-{{ $feature['number'] }}" class="flex scroll-mt-20 items-start gap-4 px-5 py-4" data-feature="{{ $feature['number'] }}">
                                <form method="POST" action="{{ route($feature['voted'] ? 'whats-new.vote.destroy' : 'whats-new.vote', $feature['number']) }}" class="flex-shrink-0">
                                    @csrf
                                    @if ($feature['voted'])
                                        @method('DELETE')
                                    @endif
                                    <x-lifna::button variant="secondary" :icon="$feature['voted'] ? 'lucide:check' : 'lucide:chevron-up'" :pressed="$feature['voted']" class="min-w-[4rem] [@media(pointer:coarse)]:min-h-11"
                                        :label="'Vote for '.$feature['title'].', '.trans_choice('{0} no votes|{1} 1 vote|[2,*] :count votes', $feature['votes'])"><span class="font-mono tabular-nums">{{ $feature['votes'] }}</span></x-lifna::button>
                                </form>
                                <div class="min-w-0 flex-1 text-sm">
                                    <h3 class="break-words font-medium text-fg">{{ $feature['title'] }}</h3>
                                    @if (filled($feature['summary']))
                                        <p class="mt-0.5 break-words text-fg-muted">{{ $feature['summary'] }}</p>
                                    @endif
                                    <a href="{{ $feature['url'] }}" target="_blank" rel="noopener noreferrer" class="mt-1 inline-block text-xs text-fg-muted underline underline-offset-2 hover:text-fg">#{{ $feature['number'] }} on GitHub</a>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-lifna::card>
        @endif
    </div>
</x-layouts.app>
