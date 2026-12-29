@php
    // Before anything is typed: what needs this person, then what they had open last, then the places in Pilot. Typing
    // searches everything else through SearchController. Only links this person can already reach appear.
    $openTask = request()->route('task');
    $openTaskId = $openTask instanceof \App\Models\Task ? $openTask->id : null;
    $waiting = $sidebar['waiting']->reject(fn (array $item) => $item['task']->id === $openTaskId);
    $shownWaiting = $waiting->take(3);
    $commandItems = $shownWaiting->map(fn (array $item) => [
        'label' => $item['task']->title,
        'href' => route('projects.tasks.show', [$item['task']->project_id, $item['task']]),
        'group' => 'Needs you',
        'icon' => $item['state']['icon'],
        'hint' => $item['state']['label'],
    ])->values()->all();
    if ($waiting->count() > $shownWaiting->count()) {
        $commandItems[] = ['label' => "All {$sidebar['needsYou']} tasks that need you", 'href' => route('tasks.index', ['scope' => \App\Services\Tasks\TaskWorkspace::FEEDBACK]), 'group' => 'Needs you', 'icon' => 'lucide:inbox'];
    }
    foreach ($recentTasks->reject(fn ($task) => $task->id === $openTaskId || $shownWaiting->contains(fn (array $item) => $item['task']->id === $task->id))->take(3) as $task) {
        $commandItems[] = ['label' => $task->title, 'href' => route('projects.tasks.show', [$task->project_id, $task]), 'group' => 'Recently viewed', 'icon' => 'lucide:history', 'hint' => $task->ticketRef()];
    }
    if ($canStartTask) {
        $commandItems[] = ['label' => 'New task', 'href' => route('tasks.new'), 'group' => 'Go to', 'icon' => 'lucide:plus'];
    }
    foreach ([
        // These belong to a team, and answer 404 to someone who is in none.
        ...($currentOrganisation ? [
            ['Needs you', route('tasks.index', ['scope' => 'feedback']), 'lucide:inbox'],
            ['All tasks', route('tasks.index', ['scope' => 'all']), 'lucide:list-checks'],
            ...($ticketsProject ? [['Tickets', route('projects.tickets', $ticketsProject), 'lucide:ticket']] : []),
            ['Radar', route('radar'), 'lucide:radar'],
            ['Workflows', route('settings.workflows'), 'lucide:workflow'],
            ['Repositories', route('repositories.index'), 'lucide:folder-git-2'],
        ] : [['New team', route('teams.create'), 'lucide:plus']]),
        ['Overview', route('dashboard'), 'lucide:layout-dashboard'],
        ['Settings', route('settings.index'), 'lucide:settings'],
        ['Notifications', route('settings.notifications'), 'lucide:bell'],
        ['Your account', route('settings.account'), 'lucide:user-round'],
        ['Help', route('help.index'), 'lucide:life-buoy'],
        ['What\'s new', route('whats-new'), 'lucide:megaphone'],
        ...($me->isSuperAdmin() ? [['Super admin', route('admin.overview'), 'lucide:shield-check']] : []),
    ] as [$label, $href, $icon]) {
        $commandItems[] = ['label' => $label, 'href' => $href, 'group' => 'Go to', 'icon' => $icon];
    }
    foreach ($organisations as $org) {
        if (! $org->is($currentOrganisation)) {
            $commandItems[] = ['label' => 'Switch to '.$org->name, 'action' => 'switch-team:'.$org->id, 'group' => 'Teams', 'icon' => $org->personal ? 'lucide:user-round' : 'lucide:building-2'];
        }
    }
@endphp
<div @if ($currentOrganisation) data-global-search="{{ route('search') }}" @if ($canStartTask) data-search-tickets="{{ route('search.tickets') }}" @endif @endif>
    <x-lifna::command-palette id="pilot-command" :items="$commandItems" label="Search" :placeholder="$currentOrganisation ? 'Search tasks, tickets and settings…' : 'Jump to…'" />
</div>
@foreach ($organisations as $org)
    @unless ($org->is($currentOrganisation))
        <form method="POST" action="{{ route('organisations.switch', $org) }}" class="hidden" data-switch-team="{{ $org->id }}">@csrf</form>
    @endunless
@endforeach
