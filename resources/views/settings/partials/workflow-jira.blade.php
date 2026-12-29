{{-- What happens to a ticket at one step of the workflow, for each Jira project that uses it. --}}
@php
    use App\Services\Workflows\JiraSteps;
    $field = "jira[{$event}]";
    $dom = "jira-{$event}";
    $comment = JiraSteps::COMMENTS[$event] ?? null;
    $pressed = in_array($event, JiraSteps::PRESSED, true);
@endphp
<fieldset class="border-t border-line pt-5" data-jira-event="{{ $event }}">
    <legend class="float-left mb-3 flex w-full items-center gap-2 text-sm font-medium text-fg"><x-lifna::brand-logo brand="jira" size="sm" /> {{ $title }}</legend>
    <div class="clear-both space-y-4">
        {{-- Projects that usually follow another workflow are folded, because only a label can send their tickets here. --}}
        @foreach ($usualLinks->isEmpty() ? [$links, collect()] : [$usualLinks, $links->diff($usualLinks)] as $group)
        @continue ($group->isEmpty())
        @if ($loop->last)
            <details class="group/others" data-other-projects>
                <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 text-sm text-fg-muted [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="text-base transition-transform group-open/others:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
                    {{ $group->pluck('jira_project_key')->join(', ', ' and ') }}, usually on another workflow
                </summary>
                <div class="mt-2 space-y-4">
        @endif
        @foreach ($group as $link)
            @php
                $key = $link->jira_project_key;
                $choice = $step['projects'][$key];
                $known = $statuses[$key] ?? null;
                $gone = $known && $choice['status'] !== '' && ! in_array($choice['status'], array_column($known, 'id'), true);
            @endphp
            <div class="grid gap-x-3 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]" data-jira-project="{{ $key }}">
                <p class="font-mono text-xs text-fg-muted sm:pt-2.5">{{ $key }}</p>
                <div class="min-w-0 space-y-2">
                    @if ($known)
                        <x-lifna::select :id="$dom.'-'.$key" :name="$field.'[projects]['.$key.'][status]'" :aria-label="$title.', move '.$key.' tickets to'" :invalid="$gone" class="sm:!w-72">
                            <option value="">Leave the ticket where it is</option>
                            @if ($gone)
                                <option value="{{ $choice['status'] }}" selected>A status Jira no longer has</option>
                            @endif
                            @foreach ($known as $status)
                                <option value="{{ $status['id'] }}" @selected($choice['status'] === $status['id'])>Move it to {{ $status['name'] }}</option>
                            @endforeach
                        </x-lifna::select>
                        @if ($gone)
                            <p class="text-xs text-danger-fg">{{ $key }} no longer has this status. Choose another.</p>
                        @endif
                    @else
                        <input type="hidden" name="{{ $field }}[projects][{{ $key }}][status]" value="{{ $choice['status'] }}">
                        <p class="text-sm text-fg-muted sm:pt-2">{{ $choice['status'] === '' ? 'Leaves the ticket where it is.' : 'Moves it to the status you chose.' }} Pilot can't read this project's statuses with your Atlassian account just now, so this can't be changed.</p>
                    @endif
                    @if ($comment)
                        <input type="hidden" name="{{ $field }}[projects][{{ $key }}][comment]" value="0">
                        <x-lifna::checkbox :id="$dom.'-'.$key.'-comment'" :name="$field.'[projects]['.$key.'][comment]'" value="1" :checked="$choice['comment']" :label="'Comment with '.$comment" />
                    @endif
                </div>
            </div>
        @endforeach
        @if ($loop->last)
                </div>
            </details>
        @endif
        @endforeach

        @if ($event === \App\Models\JiraProjectLink::STAGE_PICKED_UP)
            <div class="flex items-start justify-between gap-4">
                <label for="{{ $dom }}-assign" class="min-w-0 cursor-pointer">
                    <span class="block text-sm font-medium text-fg">Assign the ticket</span>
                    <span class="mt-0.5 block text-xs text-fg-muted">To whoever picked it up.</span>
                </label>
                <input type="hidden" name="{{ $field }}[assign]" value="0">
                <x-lifna::toggle :id="$dom.'-assign'" :name="$field.'[assign]'" value="1" :checked="$step['assign']" />
            </div>
        @endif

        @if ($pressed)
            <p class="text-xs text-fg-muted">This happens when someone presses Move to UAT on the task, so there is nothing more to approve.</p>
        @else
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <x-lifna::label :for="$dom.'-moves'">{{ $event === \App\Models\JiraProjectLink::STAGE_PICKED_UP ? 'Moving and assigning' : 'Moving the ticket' }}</x-lifna::label>
                    <x-lifna::select :id="$dom.'-moves'" :name="$field.'[moves]'">
                        @foreach (JiraSteps::MODES as $value => $label)
                            <option value="{{ $value }}" @selected($step['moves'] === $value)>{{ $label }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                @if ($comment)
                    <div>
                        <x-lifna::label :for="$dom.'-comments'">Commenting</x-lifna::label>
                        <x-lifna::select :id="$dom.'-comments'" :name="$field.'[comments]'">
                            @foreach (JiraSteps::MODES as $value => $label)
                                <option value="{{ $value }}" @selected($step['comments'] === $value)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                @endif
            </div>
        @endif
    </div>
</fieldset>
