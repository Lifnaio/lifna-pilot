<?php

namespace App\Services\Reports;

use App\Models\User;

/**
 * How each person has arranged the cards on their Dashboard. The layout is theirs alone and the
 * same in every team; a card they can't use in a team (such as AI spend) is left where it was.
 */
class DashboardLayout
{
    public const MAIN = 'main';

    public const SIDE = 'side';

    /** @var array<string, array{title: string, description: string, column: string, shown: bool}> */
    public const CARDS = [
        'needs-you' => ['title' => 'Needs you', 'description' => 'Questions, plans and pull requests waiting on you.', 'column' => self::MAIN, 'shown' => true],
        'pick-up-next' => ['title' => 'Pick up next', 'description' => 'Tickets assigned to you that nobody has picked up yet.', 'column' => self::MAIN, 'shown' => true],
        'in-progress' => ['title' => 'In progress', 'description' => 'Tasks Pilot or your teammates are working on.', 'column' => self::MAIN, 'shown' => true],
        'open-pull-requests' => ['title' => 'Open pull requests', 'description' => 'Pull requests from Pilot that are waiting to be merged.', 'column' => self::MAIN, 'shown' => false],
        'stats' => ['title' => 'At a glance', 'description' => 'Tasks in progress, open pull requests, merges and spend this month.', 'column' => self::SIDE, 'shown' => true],
        'spend-chart' => ['title' => 'AI spend', 'description' => 'Daily AI spend this month against your budget.', 'column' => self::SIDE, 'shown' => true],
        'spend-by-project' => ['title' => 'Spend by group', 'description' => 'Which groups of repositories your AI spend went on this month.', 'column' => self::SIDE, 'shown' => false],
        'recently-merged' => ['title' => 'Recently merged', 'description' => 'Pull requests merged in the last two weeks.', 'column' => self::SIDE, 'shown' => true],
        'projects' => ['title' => 'Repository groups', 'description' => 'Your team\'s most recently updated groups of repositories.', 'column' => self::SIDE, 'shown' => true],
    ];

    /**
     * @param  list<string>  $available  the cards this person can use in the current team
     * @return array{main: list<string>, side: list<string>, hidden: list<string>}
     */
    public function for(User $user, array $available): array
    {
        $layout = [self::MAIN => [], self::SIDE => [], 'hidden' => []];
        $placed = [];

        foreach ($this->saved($user) as $entry) {
            $placed[] = $entry['card'];
            if (in_array($entry['card'], $available, true)) {
                $layout[$entry['hidden'] ? 'hidden' : $entry['column']][] = $entry['card'];
            }
        }

        // Cards that arrive after someone arranged their Dashboard go where everyone else gets them.
        foreach (self::CARDS as $card => $definition) {
            if (! in_array($card, $placed, true) && in_array($card, $available, true)) {
                $layout[$definition['shown'] ? $definition['column'] : 'hidden'][] = $card;
            }
        }

        return $layout;
    }

    /** @param  array{main?: list<string>, side?: list<string>, hidden?: list<string>}  $layout */
    public function save(User $user, array $layout): void
    {
        $entries = [];
        $seen = [];

        foreach ([self::MAIN, self::SIDE, 'hidden'] as $place) {
            foreach ($layout[$place] ?? [] as $card) {
                if (! isset(self::CARDS[$card]) || in_array($card, $seen, true)) {
                    continue;
                }
                $seen[] = $card;
                $entries[] = [
                    'card' => $card,
                    'column' => $place === 'hidden' ? self::CARDS[$card]['column'] : $place,
                    'hidden' => $place === 'hidden',
                ];
            }
        }

        // A card this team doesn't offer wasn't on the page to arrange, so it keeps its old place.
        foreach ($this->saved($user) as $entry) {
            if (! in_array($entry['card'], $seen, true)) {
                $entries[] = $entry;
            }
        }

        $user->forceFill(['dashboard_layout' => $entries])->save();
    }

    public function reset(User $user): void
    {
        $user->forceFill(['dashboard_layout' => null])->save();
    }

    /** @return list<array{card: string, column: string, hidden: bool}> */
    private function saved(User $user): array
    {
        return collect($user->dashboard_layout ?? [])
            ->filter(fn ($entry) => is_array($entry) && isset(self::CARDS[$entry['card'] ?? '']))
            ->unique('card')
            ->map(fn (array $entry) => [
                'card' => $entry['card'],
                'column' => in_array($entry['column'] ?? null, [self::MAIN, self::SIDE], true) ? $entry['column'] : self::CARDS[$entry['card']]['column'],
                'hidden' => (bool) ($entry['hidden'] ?? false),
            ])
            ->values()
            ->all();
    }
}
