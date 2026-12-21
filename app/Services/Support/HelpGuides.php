<?php

namespace App\Services\Support;

/** The how-to guides on the Help page. Each slug has a view at help/guides/{slug}. */
class HelpGuides
{
    private const GUIDES = [
        'getting-started' => [
            'title' => 'Get started',
            'summary' => 'Teams, roles, repositories and your first task.',
            'icon' => 'lucide:rocket',
        ],
        'pick-up-tickets' => [
            'title' => 'Pick up tickets',
            'summary' => 'Turn a Jira ticket or GitHub issue into a task, or write one yourself.',
            'icon' => 'lucide:hand',
        ],
        'github' => [
            'title' => 'Link GitHub',
            'summary' => 'Add repositories, set branch and pull request rules, and sign in with GitHub.',
            'icon' => 'lucide:github',
        ],
        'jira' => [
            'title' => 'Link Jira',
            'summary' => 'Connect your Jira site, link projects, and let Pilot pick up and move tickets.',
            'icon' => 'lucide:ticket',
        ],
        'questions-and-plans' => [
            'title' => 'Answer questions and approve plans',
            'summary' => 'How the agent asks for what it needs, and who can approve its plans.',
            'icon' => 'lucide:messages-square',
        ],
        'task-states' => [
            'title' => 'What a task\'s status means',
            'summary' => 'Every status, the progress steps and what to do next.',
            'icon' => 'lucide:list-checks',
        ],
        'pull-requests' => [
            'title' => 'Pull requests and follow-ups',
            'summary' => 'Reviews, failed checks and merge conflicts on Pilot\'s pull requests.',
            'icon' => 'lucide:git-pull-request',
        ],
        'ai-spend' => [
            'title' => 'AI spend and budgets',
            'summary' => 'What a task costs, the spend report, budgets and planning overnight.',
            'icon' => 'lucide:wallet',
        ],
        'previews' => [
            'title' => 'Preview sites on Upsun and Vallic Cloud',
            'summary' => 'See each task\'s preview environment and read its deploy logs.',
            'icon' => 'lucide:monitor-play',
        ],
    ];

    /** @return array<string, array{title: string, summary: string, icon: string}> */
    public function all(): array
    {
        return self::GUIDES;
    }

    /** @return array{title: string, summary: string, icon: string}|null */
    public function find(string $slug): ?array
    {
        return self::GUIDES[$slug] ?? null;
    }
}
