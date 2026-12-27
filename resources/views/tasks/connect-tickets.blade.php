@php
    // The team's own sources need only this person's account. Jira can also be connected for the whole team from here.
    $rows = array_filter([
        'jira' => match (true) {
            isset($sources['jira']) => ['Jira', 'See the Jira tickets assigned to you.', 'Link Atlassian account', route('jira.connect'), true],
            $jiraAvailable && $canManage => ['Jira', 'Connect your team\'s Jira site to pick up its tickets.', 'Connect Jira', route('jira.connect'), true],
            default => null,
        },
        'github' => isset($sources['github']) ? ['GitHub', 'See the GitHub issues assigned to you.', 'Link GitHub account', $githubAvailable ? route('settings.account.github') : route('settings.account'), $githubAvailable] : null,
        'gitlab' => isset($sources['gitlab']) ? ['GitLab', 'Add your own GitLab token to see the issues assigned to you.', 'Add GitLab token', route('settings.account').'#gitlab', false] : null,
    ]);
@endphp
<x-layouts.app title="New task" width="max-w-3xl">
    <x-lifna::page-header title="New task" subtitle="Start from a ticket or describe the work. Pilot asks about anything unclear, then proposes a plan for you to approve." />

    @if ($planLimit && ! session('plan_limit'))
        <x-plan-limit :message="$planLimit" :organisation="$organisation" class="mb-6" />
    @endif

    @include('tasks.partials.start-tabs', ['on' => 'ticket', 'repositoryId' => $repository?->id])

    <section aria-labelledby="connect-h" class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-connect-tickets>
        <div class="px-4 py-4 sm:px-5">
            <h2 id="connect-h" class="text-base font-semibold text-fg">{{ $sources === [] ? 'Connect your tickets' : 'Link an account to see your tickets' }}</h2>
            <p class="mt-1 text-sm text-fg-muted">
                @if ($sources !== [])
                    Pilot lists the tickets assigned to you once it knows who you are. {{ count($rows) > 1 ? 'Link one to start; you can add others later.' : '' }}
                @elseif ($canManage)
                    Your team has nowhere to pick tickets up from yet.
                @else
                    Your team has nowhere to pick tickets up from yet. An owner or admin can connect Jira, or turn on issues for a repository.
                @endif
            </p>
        </div>
        @if ($rows !== [] || ($sources === [] && $canManage))
            <ul class="divide-y divide-line border-t border-line">
                @foreach ($rows as $brand => [$name, $description, $action, $url, $post])
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-3 px-4 py-4 sm:px-5" data-connect="{{ $brand }}">
                        <x-lifna::brand-logo :brand="$brand" size="lg" />
                        <div class="min-w-0 flex-[1_1_12rem]">
                            <h3 class="text-sm font-medium text-fg">{{ $name }}</h3>
                            <p class="mt-0.5 text-sm text-fg-muted">{{ $description }}</p>
                        </div>
                        @if ($post)
                            <form method="POST" action="{{ $url }}" class="max-sm:w-full">
                                @csrf
                                <input type="hidden" name="new_task" value="1">
                                <x-lifna::button :variant="$loop->first ? 'primary' : 'secondary'" class="max-sm:w-full">{{ $action }}</x-lifna::button>
                            </form>
                        @else
                            <x-lifna::button :href="$url" :variant="$loop->first ? 'primary' : 'secondary'" class="max-sm:w-full">{{ $action }}</x-lifna::button>
                        @endif
                    </li>
                @endforeach
                @if ($sources === [] && $canManage)
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-3 px-4 py-4 sm:px-5" data-connect="issues">
                        <iconify-icon icon="lucide:git-branch" class="text-2xl text-fg-muted" aria-hidden="true"></iconify-icon>
                        <div class="min-w-0 flex-[1_1_12rem]">
                            <h3 class="text-sm font-medium text-fg">GitHub or GitLab issues</h3>
                            <p class="mt-0.5 text-sm text-fg-muted">Turn issues on in a repository's settings.</p>
                        </div>
                        <x-lifna::button :href="route('repositories.index')" variant="secondary" class="max-sm:w-full">Open Repositories</x-lifna::button>
                    </li>
                @endif
            </ul>
        @endif
        @if (isset($sources['github']) || isset($sources['gitlab']))
            <p class="border-t border-line px-4 py-3 text-sm text-fg-muted sm:px-5">
                Have a link to an issue? <a href="{{ route('tasks.new', array_filter(['search' => 1, 'repository' => $repository?->id])) }}" class="font-medium text-fg underline underline-offset-2">Search or paste it</a> without linking an account.
            </p>
        @endif
    </section>
</x-layouts.app>
