@php
    $gitlab = $task->repository?->isGitLab() ?? false;
    $mark = $gitlab ? '!' : '#';
    $what = $gitlab ? 'merge request' : 'pull request';
    $owing = $repositoryRows->filter(fn ($row) => isset($stillToBuild[$row['repository']->full_name]))->values();
    $missing = collect($stillToBuild)->flatten()->count();
    [$built, $needed] = $partBuilt->builtFiles($missing);
    $where = $owing->count() > 1 ? 'the '.$owing->count().' '.$what.'s' : $mark.$owing->first()['number'];
@endphp
{{-- Stands where Ready for review would: nobody is asked to review or test a change that is only part of what was approved. --}}
<x-task.decision kicker="Part of the plan isn't built" :title="'Build the rest on '.$where"
    :lead="'Pilot built '.$built.' of the '.$needed.' files plan v'.$partBuilt->version.' needs. '.($partBuilt->test_steps ? 'The testing notes cover the whole plan, so they wait until the rest is built.' : 'It is ready for review once the rest is built.')
        .($canBuildRest ? '' : ' A newer plan replaced this one, so ask Pilot for a plan for the rest.')"
    id="part-built" data-part-built>
    <ul class="space-y-1.5">
        @foreach ($owing as $row)
            <li class="min-w-0"><a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-medium text-accent-fg hover:underline">{{ $row['repository']->full_name }} {{ $mark }}{{ $row['number'] }}</a></li>
        @endforeach
    </ul>
    <details class="group/fold" open>
        <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 text-sm font-medium text-fg sm:min-h-8 [&::-webkit-details-marker]:hidden">
            <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon> <span class="flex-1">Still to build</span> <span class="font-mono text-xs font-normal tabular-nums text-fg-muted">{{ $missing }} {{ $missing === 1 ? 'file' : 'files' }}</span>
        </summary>
        @foreach ($stillToBuild as $name => $files)
            @if ($owing->count() > 1)
                <p class="mt-2 pl-6 text-xs text-fg-muted [overflow-wrap:anywhere]">{{ $name }}</p>
            @endif
            <ul class="space-y-1.5 pl-6 font-mono text-xs leading-5 text-fg">
                @foreach ($files as $file)
                    <li class="[overflow-wrap:anywhere]">{{ $file }}</li>
                @endforeach
            </ul>
        @endforeach
    </details>
    <x-slot:actions>
        <div class="flex flex-wrap items-center gap-2" data-plan-buttons>
            @if ($canBuildRest)
                <form method="POST" action="{{ route('projects.tasks.plans.rest', [$project, $task, $partBuilt]) }}">
                    @csrf
                    <x-lifna::button icon="lucide:hammer" class="max-sm:h-10" data-build-rest>Build the rest</x-lifna::button>
                </form>
            @endif
            @if ($canChat)
                <x-lifna::button type="button" variant="secondary" icon="lucide:pencil" class="max-sm:h-10" data-plan-mode="changes" aria-expanded="false" aria-controls="part-built-changes">Make changes</x-lifna::button>
            @endif
            <form method="POST" action="{{ route('projects.tasks.plans.as-built', [$project, $task, $partBuilt]) }}">
                @csrf
                <x-lifna::button variant="ghost" class="max-sm:h-10" data-review-as-built>Review as it is</x-lifna::button>
            </form>
        </div>
        @if ($canChat)
            <form id="part-built-changes" method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" class="w-full" hidden data-plan-panel="changes">
                @csrf
                <label for="part-built-changes-body" class="text-sm font-medium text-fg">What should change?</label>
                <x-lifna::textarea id="part-built-changes-body" name="body" rows="3" required maxlength="20000" class="mt-1.5" aria-describedby="part-built-changes-hint" />
                <p id="part-built-changes-hint" class="mt-1.5 text-xs text-fg-muted">Pilot answers with a plan for you to approve. It replaces plan v{{ $partBuilt->version }}, so it covers the files still to build as well.</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    <x-lifna::button icon="lucide:send" class="max-sm:h-10">Send to Pilot</x-lifna::button>
                    <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-plan-mode="">Cancel</x-lifna::button>
                </div>
            </form>
        @endif
    </x-slot:actions>
</x-task.decision>
