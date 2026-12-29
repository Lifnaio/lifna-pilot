<?php

namespace App\Services\Search;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\Navigation\SettingsNavigation;
use App\Services\Tasks\TaskWorkspace;
use App\Services\Tasks\TicketPicker;
use App\Services\Tasks\TicketReference;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the search at the top of every page finds in the open team. Each part goes through the service that already decides
 * what this person may see, so a search never shows more than the pages do.
 */
class GlobalSearch
{
    private const TASKS = 8;

    private const TICKETS = 5;

    private const REPOSITORIES = 5;

    /** Other words people use for a settings page, by its key in SettingsNavigation. */
    private const SETTINGS_WORDS = [
        'account' => 'profile name email address github username gitlab token delete',
        'security' => 'password two-factor 2fa mfa authenticator recovery codes login log in',
        'notifications' => 'email push alerts bell',
        'members' => 'people team invite invitation roles permissions testers approvals access',
        'defaults' => 'labels tickets jira projects discovery hosting logs',
        'workflows' => 'steps stages approvals testing automation jira status transitions',
        'ai' => 'claude anthropic api key model opus sonnet token limit',
        'integrations' => 'jira github gitlab figma hosting logs connect',
        'spend' => 'cost budget tokens report ai',
        'billing' => 'subscription invoice payment card price seats trial',
    ];

    public function __construct(
        private readonly TaskWorkspace $workspace,
        private readonly SettingsNavigation $settings,
        private readonly TicketPicker $tickets,
    ) {}

    /** A pasted link is searched for as the ticket it names, since that is what tasks and tickets are kept under. */
    public function term(string $text): string
    {
        $text = Str::limit(Str::squish($text), 200, '');
        $reference = TicketReference::isUrl($text) ? TicketReference::parse($text) : null;

        return match (true) {
            $reference?->key !== null => $reference->key,
            $reference?->repository !== null && ! $reference->pullRequest => $reference->repository.'#'.$reference->number,
            default => $text,
        };
    }

    /** @return array{items: Collection<int, array<string, mixed>>, more: bool} */
    public function tasks(User $user, Organisation $organisation, string $term): array
    {
        $items = $this->workspace->items($user, $organisation, TaskWorkspace::ALL, $term, limit: self::TASKS + 1);

        return [
            'items' => $items->sortBy(fn (array $item) => $this->workspace->named($item['task'], $term) ? 0 : 1)->take(self::TASKS)->values(),
            'more' => $items->count() > self::TASKS,
        ];
    }

    /** @return Collection<int, ProjectRepository> */
    public function repositories(Organisation $organisation, string $term): Collection
    {
        return $this->workspace->repositories($organisation)
            ->filter(fn (ProjectRepository $repository) => $this->matches($repository->full_name, $term))
            ->take(self::REPOSITORIES)->values();
    }

    /** @return Collection<int, array{key: string, label: string, icon: string, url: string}> */
    public function settings(User $user, Organisation $organisation, string $term): Collection
    {
        $groups = $this->settings->groups($user, $organisation);

        // A page's own name counts for more than the other words for it.
        return collect([...$groups['personal'], ...$groups['team']])
            ->filter(fn (array $page) => $this->matches($page['label'].' '.(self::SETTINGS_WORDS[$page['key']] ?? ''), $term))
            ->sortBy(fn (array $page) => $this->matches($page['label'], $term) ? 0 : 1)->values();
    }

    /**
     * Tickets nobody has picked up yet, found as this person. One that is already a task they can open is left to the tasks.
     *
     * @return array{items: list<array<string, mixed>>, more: bool, failed: bool}
     */
    public function tickets(User $user, Organisation $organisation, string $term): array
    {
        $project = $organisation->roleOf($user)?->canCreateTasks() ? $this->tickets->project($organisation) : null;

        if (! $project || $this->tickets->sources($organisation) === [] || TicketReference::isUrl($term)) {
            return ['items' => [], 'more' => false, 'failed' => false];
        }

        $found = $this->tickets->list($project, $user, 'all', $term);
        $free = collect($found['tickets'])->reject(fn (array $ticket) => $ticket['task'] !== null && ! $ticket['task']->isWaitingForPickup());

        return [
            'items' => $free->sortBy(fn (array $ticket) => strcasecmp($ticket['reference'], $term) === 0 ? 0 : 1)->take(self::TICKETS)->values()->all(),
            'more' => $free->count() > self::TICKETS || array_filter($found['more']) !== [],
            'failed' => $found['errors'] !== [],
        ];
    }

    /** Every word appears somewhere in the text, whatever the order, the case or the accents. */
    private function matches(string $text, string $term): bool
    {
        $text = Str::lower(Str::ascii($text));
        $words = preg_split('/\s+/', Str::lower(Str::ascii($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $words !== [] && collect($words)->every(fn (string $word) => str_contains($text, $word));
    }
}
