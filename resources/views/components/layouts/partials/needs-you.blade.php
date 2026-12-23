{{--
    The bell's panel, as designed: the tasks waiting on this person, worked out from the tasks themselves, so nothing here is
    marked read. A native popover closes on Escape or a click elsewhere, returns focus to the bell, and works without scripts.
    Pages that stay open ask for it again (needs-you.js), as often as the number on the app icon is asked for.
--}}
@php($needsYou = $needsYouItems->count())
<div class="contents" data-bell="{{ $currentOrganisation ? route('needs-you', $currentOrganisation, absolute: false) : '' }}" data-bell-every="{{ \App\Services\Demo\DemoMode::active() ? '' : 120 }}">
<button type="button" id="needs-you-button" popovertarget="needs-you-panel" aria-haspopup="dialog" data-needs-you-button
    class="relative flex h-10 w-10 items-center justify-center rounded-control text-fg-muted transition-colors hover:bg-subtle hover:text-fg lg:h-8 lg:w-8"
    aria-label="{{ $needsYou ? trans_choice('{1} :count task needs you|[2,*] :count tasks need you', $needsYou) : 'Nothing needs you' }}">
    <iconify-icon icon="lucide:bell" class="text-base" aria-hidden="true"></iconify-icon>
    @if ($needsYou)
        <span class="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-warning ring-2 ring-surface lg:right-1 lg:top-1" aria-hidden="true" data-needs-you-count="{{ $needsYou }}"></span>
    @endif
</button>
<div id="needs-you-panel" popover role="dialog" aria-labelledby="needs-you-title" data-needs-you-panel
    class="inset-auto left-0 top-14 m-0 max-h-[calc(100dvh-3.5rem)] w-full max-w-none flex-col overflow-hidden border-0 border-b border-line bg-surface p-0 text-left text-fg shadow-overlay backdrop:bg-black/40 dark:backdrop:bg-black/60 [&:popover-open]:flex sm:left-auto sm:right-3 sm:top-[3.25rem] sm:max-h-[min(36rem,calc(100dvh-4.5rem))] sm:w-[26rem] sm:rounded-card sm:border sm:backdrop:bg-transparent dark:sm:backdrop:bg-transparent lg:right-4">
    <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-2.5">
        <h2 id="needs-you-title" class="text-sm font-semibold text-fg">Needs you <span class="ml-1 font-mono text-xs font-normal text-fg-muted">{{ $needsYou }}</span></h2>
        <x-lifna::button variant="ghost" size="sm" icon="lucide:x" label="Close" type="button" popovertarget="needs-you-panel" popovertargetaction="hide" />
    </div>
    @if ($needsYouItems->isEmpty())
        <p class="px-4 py-6 text-center text-sm text-fg-muted">Nothing is waiting on you.</p>
    @else
        <ul class="min-h-0 flex-1 divide-y divide-line overflow-y-auto overscroll-contain">
            @foreach ($needsYouItems->take(8) as $item)
                @php($failed = in_array($item['state']['reason'], ['failed', 'checks'], true))
                <li>
                    <a href="{{ route('projects.tasks.show', [$item['task']->project_id, $item['task']]) }}" class="flex gap-3 px-4 py-3 transition-colors hover:bg-subtle focus-visible:outline-offset-[-2px]">
                        <span class="mt-1.5"><x-lifna::status-dot :tone="$failed ? 'danger' : 'warning'" size="sm" :label="$failed ? 'Failed' : 'Needs you'" /></span>
                        <span class="min-w-0 flex-1">
                            <span class="block break-words text-sm font-medium text-fg">{{ $item['task']->title }}</span>
                            <span @class(['mt-0.5 block text-sm', 'text-danger-fg' => $failed, 'text-fg' => ! $failed])>{{ $item['state']['label'] }}</span>
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ implode(' · ', array_filter([$item['task']->ticketRef(), $item['task']->updated_at?->diffForHumans(short: true)])) }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line px-4 py-2.5 text-sm">
        @if ($currentOrganisation)
            <a href="{{ route('tasks.index', ['scope' => 'feedback']) }}" class="font-medium text-accent-fg hover:text-fg">Everything awaiting my feedback</a>
        @endif
        <a href="{{ route('settings.notifications') }}" class="text-fg-muted hover:text-fg">Notification settings</a>
    </div>
</div>
</div>
