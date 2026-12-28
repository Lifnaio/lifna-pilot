@php($J = \App\Services\Testing\Journey::class)
<x-monitoring.page area="testing" :title="$journey->name" :subtitle="$journey->description" :breadcrumbs="[['label' => 'Testing', 'url' => route('testing.overview')], ['label' => 'Browser journeys', 'url' => route('testing.journeys')], ['label' => $journey->name]]">
    @if ($canEdit)<x-slot:actions>
        <x-lifna::button size="sm" variant="secondary" icon="lucide:pencil" :href="route('testing.journeys.edit', $journey->key)">Edit</x-lifna::button>
        @if ($journey->isApproved())<form method="POST" action="{{ route('testing.journeys.run', $journey->key) }}">@csrf<x-lifna::button size="sm" icon="lucide:play">Run now</x-lifna::button></form>@endif
    </x-slot:actions> @endif
    <div class="grid gap-x-10 gap-y-8 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-8">
            @unless ($journey->isApproved())
                <div class="rounded-card border border-line bg-surface px-4 py-4 text-sm shadow-surface" data-approval>
                    <h2 class="font-semibold text-fg">Read this test before it runs</h2><p class="mt-1 text-fg-muted">Check that it does only what it says, on the right site. Any later change needs approving again.</p>
                    @if ($canApprove)<form method="POST" action="{{ route('testing.journeys.approve', $journey->key) }}" class="mt-3">@csrf<input type="hidden" name="version" value="{{ \App\Http\Controllers\JourneyController::fingerprint($journey) }}"><x-lifna::button icon="lucide:check">Approve this test</x-lifna::button></form>
                    @else<p class="mt-2 text-fg-muted">Someone who approves plans needs to approve it.</p>@endif
                </div>
            @endunless
            <section aria-labelledby="steps"><h2 id="steps" class="mb-2 text-sm font-semibold text-fg">Steps</h2>
                <ol class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">
                    <li class="flex gap-3 px-4 py-2.5"><span class="w-5 font-mono text-xs leading-5 text-fg-muted">1</span><span class="text-fg [overflow-wrap:anywhere]">Open <span class="font-medium">{{ $journey->path }}</span></span></li>
                    @foreach ($journey->steps as $step)<li class="flex gap-3 px-4 py-2.5"><span class="w-5 font-mono text-xs leading-5 text-fg-muted">{{ $loop->iteration + 1 }}</span><span class="min-w-0 text-fg [overflow-wrap:anywhere]">{{ $J::ACTIONS[$step['action']] }} <span class="font-medium">{{ $step['target'] }}</span>@if ($step['value'] !== ''): {{ $step['value'] }}@endif</span></li>@endforeach
                </ol>
                <h3 class="mb-2 mt-5 text-sm font-semibold text-fg">Then check</h3>
                <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">@foreach ($journey->checks as $check)<li class="px-4 py-2.5 text-fg [overflow-wrap:anywhere]">{{ $J::CHECKS[$check['kind']] }}: <span class="font-medium">{{ $check['value'] }}</span></li>@endforeach</ul>
            </section>
            <section aria-labelledby="script"><h2 id="script" class="mb-2 text-sm font-semibold text-fg">The Playwright test</h2><x-lifna::code-block :filename="$journey->file ?? 'Not in the repository yet'">{{ $script }}</x-lifna::code-block>
                <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                    @if ($task)<span class="text-fg-muted">Being added to the repository by <a class="text-fg underline underline-offset-2" href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}">a task</a>.</span>
                    @elseif ($journey->file && $journey->isApproved())<span class="text-fg-muted">Kept in the repository, so changes are reviewed with the code.</span>
                    @elseif ($canEdit && $journey->isApproved())<form method="POST" action="{{ route('testing.journeys.repository', $journey->key) }}">@csrf<x-lifna::button size="sm" variant="secondary" icon="lucide:git-pull-request">Add it to the repository</x-lifna::button></form><span class="text-fg-muted">Starts a task, which goes through your normal review.</span>
                    @else<span class="text-fg-muted">Once approved, a task can add it to the repository.</span>@endif
                </div></section>
            <section aria-labelledby="runs"><x-monitoring.heading id="runs" title="Recent runs" :count="$runs->count()" />@if ($runs->isEmpty())<p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">This journey hasn't run yet.</p>@else<x-testing.run-list :runs="$runs" caption="Recent runs of this journey" />@endif</section>
        </div>
        <aside aria-label="About this journey"><dl class="space-y-3 text-sm">
            <div><dt class="text-xs text-fg-muted">Approval</dt><dd class="mt-0.5"><x-monitoring.status :of="null" :label="$journey->isApproved() ? 'Approved'.($journey->approvedBy ? ' by '.$journey->approvedBy : '') : 'Needs reading'" :tone="$journey->isApproved() ? 'success' : 'warning'" /></dd></div>
            <div><dt class="text-xs text-fg-muted">Last passed</dt><dd class="mt-0.5 text-fg">{{ $journey->lastPassed?->diffForHumans() ?? 'Never' }}</dd></div>
            @foreach (['Website' => $journey->site->name, 'Environment' => $journey->environment, 'Repository' => $journey->site->repositories->pluck('full_name')->join(', '), 'Signs in' => $J::ACCOUNTS[$journey->account], 'Changes data' => $journey->changesData ? 'Yes, so never on Production' : 'No', 'Browser' => $J::BROWSERS[$journey->browser], 'Screen' => $J::VIEWPORTS[$journey->viewport], 'Runs' => $journey->runsWhen(), 'Gives up after' => $journey->timeout.' seconds', 'Notifies about' => \App\Services\Monitoring\Capabilities::NOTIFY[$journey->notify]] as $label => $value)<div><dt class="text-xs text-fg-muted">{{ $label }}</dt><dd class="mt-0.5 text-fg [overflow-wrap:anywhere]">{{ $value }}</dd></div>@endforeach
        </dl></aside>
    </div>
</x-monitoring.page>
