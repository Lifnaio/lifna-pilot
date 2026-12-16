@php
    use App\Services\Hosting\PreviewFinder;
    $link = fn (string $text) => '<a href="'.e($task->pull_request_url).'" target="_blank" rel="noopener noreferrer" class="font-medium text-purple-700 hover:underline">'.e($text).'</a>';
@endphp
<p class="text-xs text-slate-600" data-preview-waiting="{{ $preview['waiting_for'] }}">
    @switch ($preview['waiting_for'])
        @case (PreviewFinder::WAIT_NO_PULL_REQUEST)
            There's no {{ $task->repository?->isGitLab() ? 'merge request' : 'pull request' }} yet. {{ $preview['provider'] }} builds the preview once Pilot opens one and it's ready for review.
            @break
        @case (PreviewFinder::WAIT_DRAFT)
            {!! $task->pull_request_url ? $link(ucfirst($pullRequestName)) : e(ucfirst($pullRequestName)) !!} is still a draft. {{ $preview['provider'] }} builds the preview once it's marked ready for review.
            @break
        @default
            {{ $preview['provider'] }} hasn't built a preview for {!! $task->pull_request_url ? $link($pullRequestName) : e($pullRequestName) !!} yet. It builds one once the {{ $task->repository?->isGitLab() ? 'merge request' : 'pull request' }} is ready for review, if the project is set up to build them.
    @endswitch
</p>
