{{-- An example task from pickup to done. Swapped in as the form changes; it only ever describes. --}}
@php use App\Services\Jira\JiraStatusCheck; @endphp
<div data-overview>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        @if ($links->isNotEmpty())
            <div class="w-full sm:w-72">
                <x-lifna::label for="workflow-example">Follow an example</x-lifna::label>
                <x-lifna::select id="workflow-example" name="example" data-example>
                    @foreach ($links as $link)
                        <option value="{{ $link->jira_project_key }}" @selected($example === $link->jira_project_key)>A {{ $link->jira_project_key }} ticket</option>
                    @endforeach
                    <option value="none" @selected($example === null)>A task without a ticket</option>
                </x-lifna::select>
            </div>
        @endif
        @if ($checkable)
            <x-lifna::button type="button" variant="secondary" icon="lucide:list-checks" class="max-sm:h-11 max-sm:w-full" data-check-moves>Check these moves in Jira</x-lifna::button>
        @endif
    </div>
    <p class="mb-5 text-sm text-fg-muted">This is only an example. Nothing here changes a ticket, posts a comment or starts work.</p>
    @if ($moves)
        <x-lifna::alert tone="info" title="Checked on example tickets" class="mb-5" :live="null" data-moves-note>Jira answers for one ticket at a time. A move it allows here can still be missing for another issue type, or for a ticket in another status. When that happens the ticket stays where it is and Pilot says so on the task.</x-lifna::alert>
    @endif

    <ol class="space-y-5">
        @foreach ($lanes as $lane)
            <li>
                <h3 class="text-xs font-medium text-fg-muted">{{ $lane['title'] }}</h3>
                <ol class="mt-1.5 divide-y divide-line border-y border-line">
                    @foreach ($lane['rows'] as $row)
                        @php $move = $moves[\Illuminate\Support\Str::between($row['key'], 'jira-', '-move')] ?? null; @endphp
                        <li class="flex items-start gap-3 py-2.5" data-row="{{ $row['key'] }}">
                            <iconify-icon icon="{{ $row['icon'] }}" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                            <div class="min-w-0 flex-1 text-sm sm:flex sm:gap-4">
                                <p class="text-xs leading-5 text-fg-muted sm:w-28 sm:flex-shrink-0">{{ $row['who'] }}</p>
                                <div class="min-w-0">
                                    <p @class(['text-fg' => ! $row['off'], 'text-fg-muted' => $row['off']])>{{ $row['text'] }}</p>
                                    @if ($row['mode'] !== null && $row['mode'] !== \App\Services\Workflows\WorkflowOverview::DECIDES)
                                        <p class="mt-0.5 text-xs text-fg-muted sm:sr-only">{{ \App\Services\Workflows\WorkflowOverview::MODES[$row['mode']] }}</p>
                                    @endif
                                    @if ($row['how'])
                                        <p @class(['mt-0.5 text-xs', 'text-danger-fg' => $row['problem'], 'text-fg-muted' => ! $row['problem']])>{{ $row['how'] }}</p>
                                    @endif
                                    @if ($move && str_ends_with($row['key'], '-move'))
                                        <p @class(['mt-0.5 flex items-start gap-1.5 text-xs', 'text-warning-fg' => $move['state'] === JiraStatusCheck::REFUSED, 'text-fg-muted' => $move['state'] !== JiraStatusCheck::REFUSED]) data-move="{{ $move['state'] }}">
                                            <iconify-icon icon="{{ ['allowed' => 'lucide:check', 'refused' => 'lucide:triangle-alert', 'unknown' => 'lucide:circle-help'][$move['state']] }}" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon>
                                            <span>{{ $move['text'] }}</span>
                                        </p>
                                    @endif
                                    @if ($row['was'])
                                        <p class="mt-0.5 flex items-center gap-1.5 text-xs text-fg" data-was="{{ $row['key'] }}"><x-lifna::status-dot tone="warning" aria-hidden="true" /><span>{{ $row['was'] }}</span></p>
                                    @endif
                                </div>
                            </div>
                            @if ($row['mode'] !== null && $row['mode'] !== \App\Services\Workflows\WorkflowOverview::DECIDES)
                                <x-lifna::badge :tone="$row['mode'] === \App\Services\Workflows\WorkflowOverview::ASKS ? 'info' : 'neutral'" class="flex-shrink-0 max-sm:hidden" aria-hidden="true">{{ \App\Services\Workflows\WorkflowOverview::MODES[$row['mode']] }}</x-lifna::badge>
                            @endif
                            @if ($row['step'] && $editing)
                                <button type="button" data-go="{{ $row['step'] }}" class="-my-1 min-h-8 flex-shrink-0 text-sm font-medium text-fg underline underline-offset-4 hover:no-underline max-sm:min-h-11">Change<span class="sr-only"> what happens: {{ $row['text'] }}</span></button>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </li>
        @endforeach
    </ol>
</div>
