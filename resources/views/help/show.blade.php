<x-layouts.app :title="$guide['title']">
    <div class="flex gap-10">
        <article class="min-w-0 max-w-2xl flex-1">
            <x-lifna::page-header :title="$guide['title']" :breadcrumbs="[['label' => 'Help', 'url' => route('help.index')], ['label' => $guide['title']]]" />

            {{-- Guides are plain HTML, so these variants style them without a typography plugin. --}}
            <div data-help-guide="{{ $slug }}" class="space-y-4 break-words text-sm leading-6 text-fg
                [&_a]:font-medium [&_a]:text-accent-fg [&_a]:underline [&_a]:underline-offset-2 [&_a:hover]:text-fg
                [&_code]:rounded [&_code]:bg-subtle [&_code]:px-1 [&_code]:py-0.5 [&_code]:text-[0.8125rem] [&_code]:text-fg
                [&_dd]:mt-1 [&_dd]:text-fg-muted [&_dl]:space-y-3 [&_dt]:font-medium [&_dt]:text-fg
                [&_h2]:scroll-mt-20 [&_h2]:pt-2 [&_h2]:text-base [&_h2]:font-semibold [&_h2]:text-fg
                [&_ol]:list-decimal [&_ol]:space-y-1.5 [&_ol]:pl-5 [&_strong]:font-semibold [&_strong]:text-fg
                [&_ul]:list-disc [&_ul]:space-y-1.5 [&_ul]:pl-5">
                {!! $page['html'] !!}
            </div>

            <nav class="mt-10 flex justify-between gap-4 border-t border-line pt-4 text-sm" aria-label="More guides">
                @foreach (['previous' => 'Previous', 'next' => 'Next'] as $side => $label)
                    @if ($around[$side])
                        <a href="{{ route('help.show', $around[$side]) }}" @class(['min-w-0 text-fg-muted hover:text-fg', 'ml-auto text-right' => $side === 'next'])>
                            <span class="block text-xs">{{ $label }}</span><span class="font-medium text-fg">{{ $guides[$around[$side]]['title'] }}</span>
                        </a>
                    @endif
                @endforeach
            </nav>

            @if ($supportAvailable)
                <p class="mt-6 text-sm text-fg-muted">Didn't find your answer? <a href="{{ route('support.create', ['from' => url()->current()]) }}" class="font-medium text-accent-fg underline underline-offset-2 hover:text-fg">{{ $supportOperator ? "Contact {$supportOperator} support" : 'Contact support' }}</a></p>
            @endif
        </article>

        @if ($page['sections'] !== [])
            <nav aria-label="On this page" class="w-52 flex-shrink-0 max-lg:hidden">
                <div class="sticky top-6">
                    <p class="mb-2 text-xs font-medium text-fg-muted">On this page</p>
                    <ul class="space-y-1.5 border-l border-line text-sm">
                        @foreach ($page['sections'] as $id => $title)
                            <li><a href="#{{ $id }}" class="block pl-3 text-fg-muted hover:text-fg">{{ $title }}</a></li>
                        @endforeach
                    </ul>
                </div>
            </nav>
        @endif
    </div>
</x-layouts.app>
