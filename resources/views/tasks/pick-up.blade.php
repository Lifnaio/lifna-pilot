<x-layouts.app title="New task" width="max-w-3xl">
    <x-lifna::page-header title="New task" subtitle="Start from a ticket or describe the work. Pilot asks about anything unclear, then proposes a plan for you to approve." />

    @if ($planLimit && ! session('plan_limit'))
        <x-plan-limit :message="$planLimit" :organisation="$organisation" class="mb-6" />
    @endif

    @include('tasks.partials.start-tabs', ['on' => 'ticket', 'repositoryId' => $repository?->id])

    <x-lifna::card padding="p-0" data-pick-up>
        <div class="space-y-3 p-4 sm:p-5">
            <form method="GET" action="{{ route('tasks.new') }}" role="search" aria-label="Find a ticket" data-ticket-search>
                @if ($source !== 'all')<input type="hidden" name="source" value="{{ $source }}">@endif
                @if ($repository)<input type="hidden" name="repository" value="{{ $repository->id }}">@endif
                <x-lifna::search-input name="q" label="Title, number or link" :value="$text" maxlength="500" enterkeyhint="search" autocomplete="off" autocapitalize="off" spellcheck="false" />
            </form>
            <div class="flex flex-wrap items-center gap-1.5">
                @if (count($sources) > 1)
                    <nav class="contents" aria-label="Ticket source">
                        @foreach (['all' => 'All', ...$sources] as $key => $name)
                            {{-- A link or reference already says where its ticket is, so only words are carried to another source. --}}
                            <x-lifna::button size="sm" :variant="$source === $key ? 'secondary' : 'ghost'" :class="'max-sm:h-10'.($source === $key ? ' !border-fg !bg-subtle' : '')" :aria-current="$source === $key ? 'true' : null"
                                :href="route('tasks.new', array_filter(['source' => $key === 'all' ? null : $key, 'q' => $problem ? null : $text, 'repository' => $repository?->id]))">@if ($key !== 'all')<span aria-hidden="true" class="inline-flex"><x-lifna::brand-logo :brand="$key" size="sm" /></span>@endif{{ $name }}</x-lifna::button>
                        @endforeach
                    </nav>
                @endif
                <x-lifna::button size="sm" variant="ghost" icon="lucide:sliders-horizontal" class="ml-auto max-sm:ml-0 max-sm:h-10"
                    :href="route('projects.tickets', array_filter([$project, 'source' => $source === 'all' ? null : $source, 'repository' => $repository?->id]))">More filters</x-lifna::button>
            </div>
            @if ($repository)
                <p class="flex flex-wrap items-center gap-x-2 text-xs text-fg-muted" data-pick-up-repository>
                    <span>Starting from <span class="font-mono text-fg">{{ $repository->full_name }}</span></span>
                    <a href="{{ route('tasks.new', array_filter(['source' => $source === 'all' ? null : $source])) }}" class="font-medium text-fg underline underline-offset-2">Show every repository</a>
                </p>
            @endif
            @if ($problem)
                <x-lifna::alert tone="warning" data-ticket-problem>
                    {{ $problem }}
                    @if ($linkJira) <a href="{{ route('settings.jira') }}" class="font-medium underline">Jira settings</a>@endif
                </x-lifna::alert>
            @endif
        </div>
        <div class="border-t border-line" data-lazy-fragment="{{ $list }}" data-lazy-error="Your tickets could not be loaded. Try again in a moment.">
            <p class="flex items-center gap-2 px-4 py-4 text-sm text-fg-muted sm:px-5" role="status" data-lazy-loading>
                <iconify-icon icon="lucide:loader-circle" class="motion-safe:animate-spin" aria-hidden="true"></iconify-icon> Looking for tickets…
            </p>
        </div>
    </x-lifna::card>

    @include('projects.partials.ticket-preview-dialog')
</x-layouts.app>
