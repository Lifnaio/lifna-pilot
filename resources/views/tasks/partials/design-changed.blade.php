{{-- Always here on the latest plan, so designs.js has somewhere to put the notice when Figma has something new. --}}
<div data-design-changed>
    @if (($designChanges ?? collect())->isNotEmpty())
        <div class="space-y-3 border-t border-line p-4">
            <x-lifna::alert tone="warning" :live="($fresh ?? false) ? null : false" :title="($designChanges->count() === 1 ? 'The design changed' : $designChanges->count().' designs changed').' after this plan was written'">
                @foreach ($designChanges as $change)
                    <div @class(['mt-4' => ! $loop->first])>
                        <p>
                            <span class="font-medium text-fg">{{ $change['design']->label() }}.</span>
                            @if ($change['after']->edited_by && $change['after']->edited_at)
                                The file was last edited by {{ $change['after']->edited_by }} {{ $change['after']->edited_at->diffForHumans() }}.
                            @endif
                            {{ $change['description'] }}
                        </p>
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            @foreach ([[$change['before'], "Used in plan v{$designPlan->version}"], [$change['after'], 'In Figma now']] as [$snapshot, $label])
                                @if ($snapshot)
                                    <figure>
                                        <x-figma.frame :project="$project" :task="$task" :design="$change['design']" :snapshot="$snapshot" :label="$label" fit="aspect-[1280/800] w-full object-contain object-top" />
                                        <figcaption class="mt-1 text-xs text-fg-muted">{{ $label }}</figcaption>
                                    </figure>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
                @if ($canEditDesigns)
                    <x-slot:actions>
                        <form method="POST" action="{{ route('projects.tasks.plans.design.update', [$project, $task, $designPlan]) }}">
                            @csrf
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:refresh-cw" class="max-sm:h-10">Update the plan</x-lifna::button>
                        </form>
                        @if ($canKeepPlan)
                            <form method="POST" action="{{ route('projects.tasks.plans.design.keep', [$project, $task, $designPlan]) }}">
                                @csrf
                                <x-lifna::button size="sm" variant="ghost" class="max-sm:h-10">Keep plan v{{ $designPlan->version }}</x-lifna::button>
                            </form>
                        @endif
                    </x-slot:actions>
                @endif
            </x-lifna::alert>
        </div>
    @endif
</div>
