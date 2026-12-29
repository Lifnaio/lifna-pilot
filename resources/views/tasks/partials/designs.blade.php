{{-- Figma designs on the task. Everyone sees the saved copies; only people who work on the task add, remove or open them. --}}
@php
    $shown = $designs->filter(fn ($design) => $design->latestSnapshot !== null);
    $changed = $designChanges->keyBy(fn ($change) => $change['design']->id);
    $links = $designs->count() === 1 ? '1 link' : $designs->count().' links';
    $frames = $designs->count() === 1 ? '1 frame' : $designs->count().' frames';
    // Nothing has been opened and this person could be the one to open it, so say only that.
    $connectFirst = $designs->isNotEmpty() && $shown->isEmpty() && ! $figmaConnection;
    $fromTicket = $task->external_id && $designs->contains('source', \App\Models\TaskDesign::SOURCE_TICKET);
@endphp
@if ($designs->isNotEmpty() || ($figmaAvailable && $canEditDesigns))
<x-task.details-card title="Designs" collapsible :open="$changed->isNotEmpty() || $connectFirst" :summary="$designs->isEmpty() ? 'None' : ($connectFirst ? $links : $frames)" data-task-designs>
    @if ($changed->isNotEmpty())
        <x-slot:verdict><x-lifna::badge tone="warning">Changed</x-lifna::badge></x-slot:verdict>
    @endif
    @if ($connectFirst)
        <div class="px-3.5 py-3 text-sm">
            <p class="font-medium text-fg">{{ $fromTicket ? $task->external_id : 'This task' }} links to {{ $designs->count() === 1 ? 'a Figma design' : $designs->count().' Figma designs' }}</p>
            @if ($figmaAvailable && $canEditDesigns)
                <p class="mt-0.5 text-xs text-fg-muted">Connect your Figma account so Pilot can show it here and plan from it.</p>
                <x-figma.connect-button :task="$task" size="sm" class="mt-3" />
            @else
                <p class="mt-0.5 text-xs text-fg-muted">Nobody working on this task has opened it in Pilot yet.</p>
            @endif
        </div>
    @elseif ($designs->isNotEmpty())
        <ul class="divide-y divide-line">
            @foreach ($designs as $design)
                @php
                    $snapshot = $design->latestSnapshot;
                    $reader = $design->user;
                    $mine = $reader?->is(auth()->user()) ?? false;
                    $paused = $reader?->figmaConnection?->isPaused() ? \App\Services\Figma\FigmaPaused::when($reader->figmaConnection->paused_until) : null;
                    $lost = $design->status === \App\Models\TaskDesign::STATUS_NO_ACCESS;
                @endphp
                <li class="flex items-start gap-3 px-3.5 py-3" data-task-design="{{ $design->id }}">
                    @if ($snapshot)
                        <x-figma.frame :project="$project" :task="$task" :design="$design" :snapshot="$snapshot" :removable="$canEditDesigns" class="h-14 w-[5.5rem] flex-shrink-0" />
                    @else
                        <span class="flex h-14 w-[5.5rem] flex-shrink-0 items-center justify-center rounded-control border border-line bg-subtle text-fg-muted"><iconify-icon icon="{{ $lost ? 'lucide:lock' : 'lucide:image' }}" class="text-base" aria-hidden="true"></iconify-icon></span>
                    @endif
                    <div class="min-w-0 flex-1 text-sm">
                        @if ($snapshot)
                            <p class="font-medium text-fg [overflow-wrap:anywhere]">{{ $design->label() }}</p>
                            <p class="mt-0.5 text-xs text-fg-muted [overflow-wrap:anywhere]">{{ $paused || $lost ? 'Saved copy from '.$snapshot->created_at->diffForHumans() : ($design->source === \App\Models\TaskDesign::SOURCE_TICKET && $task->external_id ? 'From '.$task->external_id : ($design->file_name ?? 'From Figma')) }}</p>
                            @if ($lost)
                                <p class="mt-1.5 text-xs text-fg">{{ $mine ? 'Your Figma account' : ($reader ? $reader->name.'\'s Figma account' : 'Pilot') }} can no longer open this, so Pilot can't tell if it changes.</p>
                            @elseif ($paused)
                                <p class="mt-1.5 flex items-start gap-1.5 text-xs text-fg"><iconify-icon icon="lucide:clock" class="mt-0.5 flex-shrink-0 text-fg-muted" aria-hidden="true"></iconify-icon><span>Figma has paused reads for {{ $mine ? 'your' : $reader->name.'\'s' }} account. Pilot can check for changes again {{ $paused }}.</span></p>
                            @endif
                            @if ($changed->has($design->id))
                                <p class="mt-1 flex items-center gap-1.5 text-xs text-fg"><span aria-hidden="true" class="inline-flex"><x-lifna::status-dot tone="warning" size="sm" /></span> Changed since plan v{{ $designPlan->version }}</p>
                            @endif
                        @elseif ($lost && $mine)
                            <p class="font-medium text-fg">Your Figma account can't open this</p>
                            <p class="mt-0.5 text-xs text-fg-muted">Ask the file's owner to share it with you, then check again.</p>
                        @elseif ($paused && $mine)
                            <p class="font-medium text-fg">Not opened yet</p>
                            <p class="mt-0.5 text-xs text-fg-muted">Figma has paused reads for your account. Pilot can open it {{ $paused }}.</p>
                        @else
                            <p class="font-medium text-fg">Not opened yet</p>
                            <p class="mt-0.5 text-xs text-fg-muted">{{ $figmaConnection ? 'Pilot can open it with your Figma account.' : 'Connect your Figma account to show it here.' }}</p>
                        @endif
                        @if ($figmaAvailable && $canEditDesigns && ($lost || ! $snapshot))
                            @if (! $figmaConnection)
                                <x-figma.connect-button :task="$task" size="sm" class="mt-2" />
                            @elseif (! $figmaConnection->isPaused())
                                <form method="POST" action="{{ route('projects.tasks.designs.open', [$project, $task]) }}" class="mt-2">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" :icon="$lost ? 'lucide:refresh-cw' : 'lucide:image'" class="max-sm:h-10">{{ $lost && $mine ? 'Check again' : 'Open design' }}</x-lifna::button>
                                </form>
                            @endif
                        @endif
                    </div>
                    <div class="-mr-1.5 flex flex-shrink-0 flex-col">
                        <a href="{{ $design->url() }}" target="_blank" rel="noopener noreferrer" class="flex h-8 w-8 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg" title="Open in Figma"><iconify-icon icon="lucide:external-link" class="text-sm" aria-hidden="true"></iconify-icon><span class="sr-only">Open {{ $design->label() }} in Figma</span></a>
                        @if ($canEditDesigns && ! $snapshot)
                            <form method="POST" action="{{ route('projects.tasks.designs.destroy', [$project, $task, $design]) }}">
                                @csrf
                                @method('DELETE')
                                <button class="flex h-8 w-8 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg" title="Remove from this task"><iconify-icon icon="lucide:x" class="text-sm" aria-hidden="true"></iconify-icon><span class="sr-only">Remove this design link</span></button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($figmaAvailable && $canEditDesigns && $figmaConnection)
            <div class="border-t border-line px-2 py-1.5"><x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:plus" class="max-sm:h-10" data-lifna-open="add-design">Add design</x-lifna::button></div>
        @endif
    @else
        <div class="px-3.5 py-3">
            <p class="text-xs text-fg-muted">Paste a Figma link in the message box, or add one here.</p>
            @if ($figmaConnection)
                <x-lifna::button type="button" size="sm" variant="secondary" icon="lucide:plus" class="mt-2.5 max-sm:h-10" data-lifna-open="add-design">Add design</x-lifna::button>
            @else
                <x-figma.connect-button :task="$task" size="sm" class="mt-2.5" />
            @endif
        </div>
    @endif
</x-task.details-card>
@endif
