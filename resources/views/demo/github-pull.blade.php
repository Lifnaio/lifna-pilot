@php
    $state = $pr['merged'] ? ['Merged', 'accent', 'lucide:git-merge'] : ($pr['state'] === 'closed' ? ['Closed', 'danger', 'lucide:git-pull-request-closed'] : ($pr['draft'] ? ['Draft', 'neutral', 'lucide:git-pull-request-draft'] : ['Open', 'success', 'lucide:git-pull-request']));
    $canWrite = in_array($myAccess, ['write', 'admin'], true);
    $open = $pr['state'] === 'open';
    $act = fn (string $action) => route('demo.github.pull.act', ['owner' => Str::before($fullName, '/'), 'repo' => Str::after($fullName, '/'), 'number' => $number, 'action' => $action]);
@endphp
<x-layouts.app :title="$pr['title'].' #'.$number">
    <x-lifna::page-header :title="$pr['title']" :subtitle="$fullName.' #'.$number.' · '.$pr['head'].' into '.$pr['base'].' · simulated GitHub'"
        :breadcrumbs="array_values(array_filter([['label' => 'Demonstration guide', 'url' => route('demo.guide')], $task ? ['label' => 'Back to the task', 'url' => route('projects.tasks.show', [$task->project_id, $task->id])] : null, ['label' => 'Pull request #'.$number]]))" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-lifna::card :level="2" title="Checks">
                <ul class="divide-y divide-line text-sm">
                    @forelse ($checks as $check)
                        @php($icon = match ($check['conclusion'] ?? null) { 'success' => ['lucide:circle-check', 'text-success-fg', 'Passed'], 'failure' => ['lucide:circle-x', 'text-danger-fg', 'Failed'], default => ['lucide:loader-circle', 'text-fg-muted motion-safe:animate-spin', 'Running'] })
                        <li class="flex items-center gap-2 py-2">
                            <iconify-icon icon="{{ $icon[0] }}" class="{{ $icon[1] }}" aria-hidden="true"></iconify-icon>
                            <span class="font-medium text-fg">{{ $check['name'] }}</span>
                            <span class="text-fg-muted">{{ $icon[2] }}</span>
                        </li>
                    @empty
                        <li class="py-2 text-fg-muted">No checks have run yet.</li>
                    @endforelse
                </ul>
                @if ($canWrite)
                    <div class="mt-4 flex flex-wrap gap-2">
                        <form method="POST" action="{{ $act('checks-pass') }}">@csrf<x-lifna::button size="sm" variant="secondary" icon="lucide:rotate-cw">Re-run checks</x-lifna::button></form>
                        <form method="POST" action="{{ $act('checks-fail') }}">@csrf<x-lifna::button size="sm" variant="ghost" icon="lucide:flask-conical">Re-run with a failure</x-lifna::button></form>
                    </div>
                @endif
            </x-lifna::card>

            <x-lifna::card :level="2" :title="count($files).' files changed'">
                <ul class="space-y-1 break-all font-mono text-xs">
                    @foreach ($files as $file)
                        <li><span class="text-fg-muted">{{ $file['status'] === 'added' ? 'A' : 'M' }}</span> {{ $file['path'] }}</li>
                    @endforeach
                </ul>
            </x-lifna::card>

            <x-lifna::card :level="2" title="Commits and reviews">
                <ol class="space-y-2 text-sm">
                    @foreach ($commits as $commit)
                        <li><span class="font-mono text-xs text-fg-muted">{{ substr($commit['sha'], 0, 7) }}</span> {{ Str::of($commit['message'])->before("\n") }}</li>
                    @endforeach
                    @foreach ($pr['reviews'] ?? [] as $review)
                        <li><strong>{{ '@'.$review['login'] }}</strong> {{ $review['state'] === 'APPROVED' ? 'approved' : 'requested changes' }}@if ($review['body'] !== ''): {{ $review['body'] }}@endif</li>
                    @endforeach
                </ol>
            </x-lifna::card>
        </div>

        <div class="space-y-6">
            <x-lifna::card :level="2" title="Status">
                <x-lifna::badge :tone="$state[1]" :icon="$state[2]">{{ $state[0] }}</x-lifna::badge>
                @if ($open && $canWrite)
                    <div class="mt-4 flex flex-col gap-2">
                        @if ($pr['draft'])
                            <form method="POST" action="{{ $act('ready') }}">@csrf<x-lifna::button variant="secondary" class="w-full">Ready for review</x-lifna::button></form>
                        @endif
                        <form method="POST" action="{{ $act('merge') }}">@csrf<x-lifna::button class="w-full" icon="lucide:git-merge">Merge pull request</x-lifna::button></form>
                        <form method="POST" action="{{ $act('close') }}">@csrf<x-lifna::button variant="ghost" class="w-full">Close without merging</x-lifna::button></form>
                    </div>
                @elseif ($open)
                    <p class="mt-3 text-sm text-fg-muted">You can review this pull request but not merge it: your simulated GitHub account has read access.</p>
                @endif
            </x-lifna::card>

            @if ($open && $myAccess)
                <x-lifna::card :level="2" title="Review">
                    <form method="POST" action="{{ $act('request-changes') }}" class="space-y-3">
                        @csrf
                        <x-lifna::label for="review-body">Comment</x-lifna::label>
                        <x-lifna::textarea id="review-body" name="body" rows="3" maxlength="2000" :invalid="$errors->has('body')">{{ old('body') }}</x-lifna::textarea>
                        <x-lifna::field-error :messages="$errors->get('body')" />
                        <div class="flex flex-wrap gap-2">
                            <x-lifna::button variant="secondary" size="sm">Request changes</x-lifna::button>
                            <x-lifna::button variant="secondary" size="sm" formaction="{{ $act('approve') }}">Approve</x-lifna::button>
                        </div>
                    </form>
                </x-lifna::card>
            @endif
        </div>
    </div>
</x-layouts.app>
