@php
    // Search or jump to: the person's tasks first, then the places in Pilot, then switching team. Only links and
    // actions this person can already reach from the page appear, so the list grants nothing new.
    $commandItems = collect($sidebar['groups'])->flatMap(fn (array $group) => $group['items'])
        ->map(fn (array $item) => [
            'label' => $item['task']->title,
            'href' => route('projects.tasks.show', [$item['task']->project_id, $item['task']]),
            'group' => 'Tasks',
            'icon' => 'lucide:circle-dot',
            'hint' => $item['task']->ticketRef() ?? $item['state']['label'],
        ])->values()->all();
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
<x-lifna::command-palette id="pilot-command" :items="$commandItems" placeholder="Search tasks or jump to…" />
@foreach ($organisations as $org)
    @unless ($org->is($currentOrganisation))
        <form method="POST" action="{{ route('organisations.switch', $org) }}" class="hidden" data-switch-team="{{ $org->id }}">@csrf</form>
    @endunless
@endforeach
