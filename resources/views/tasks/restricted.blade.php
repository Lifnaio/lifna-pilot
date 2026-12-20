{{-- Shown to someone invited to a task that works on a repository GitHub says they can't read.
     Deliberately says who invited them and nothing else: no title, repository, ticket or plan. --}}
<x-layouts.app title="Restricted task">
    <div class="mx-auto max-w-xl py-8" data-restricted-task>
        <x-lifna::card>
            <div class="flex items-start gap-3">
                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control bg-subtle text-fg-muted">
                    <iconify-icon icon="lucide:lock" class="text-lg" aria-hidden="true"></iconify-icon>
                </span>
                <div class="min-w-0 flex-1">
                    <h1 class="text-base font-semibold text-fg">
                        {{ $inviter ? "Review request from {$inviter->name}" : 'You don\'t have access to this task yet' }}
                    </h1>
                    <p class="mt-1 text-sm text-fg-muted">
                        {{ $inviter ? "{$inviter->name} invited you to this task." : 'You are on this task.' }}
                        It works on a repository that you can't read where it is hosted, so Pilot can't show you its conversation, plan or changes.
                    </p>
                </div>
            </div>

            @if (! $linked)
                <x-lifna::alert tone="info" class="mt-4" title="Connect your own account first">
                    Pilot checks access against your own GitHub or GitLab account, and it doesn't know yours yet.
                    <a href="{{ route('settings.account') }}" class="font-medium underline">Link GitHub or connect GitLab on your account page</a>, then open this task again.
                </x-lifna::alert>
            @endif

            <div class="mt-5 flex flex-col items-start gap-3 border-t border-line pt-4 sm:flex-row sm:items-center">
                @if ($requested)
                    <x-lifna::badge tone="info" data-access-requested>Access requested</x-lifna::badge>
                    <p class="text-sm text-fg-muted">Pilot has told the people who can give you access. The task opens here once they do.</p>
                @else
                    <form method="POST" action="{{ route('tasks.request-access', $task->id) }}">
                        @csrf
                        <x-lifna::button icon="lucide:key-round">Request access</x-lifna::button>
                    </form>
                    <p class="min-w-0 flex-1 text-sm text-fg-muted">Pilot follows GitHub's and GitLab's permissions and can't grant access itself. It asks the repository's administrators for you.</p>
                @endif
            </div>
        </x-lifna::card>
        <p class="mt-3 text-center text-sm"><a href="{{ route('tasks.index') }}" class="text-fg-muted hover:text-fg hover:underline">Back to your tasks</a></p>
    </div>
</x-layouts.app>
