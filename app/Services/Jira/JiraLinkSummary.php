<?php

namespace App\Services\Jira;

use App\Models\JiraProjectLink;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Says in a few words what a linked Jira project is set to do, so its settings read at a glance while folded. */
class JiraLinkSummary
{
    /** @param  list<array{id: string, name: string}>|null  $statuses  the Jira project's own statuses, or null when they couldn't be loaded */
    public function __construct(private readonly JiraProjectLink $link, private readonly ?array $statuses) {}

    public function purpose(): string
    {
        return $this->link->purpose === JiraProjectLink::PURPOSE_SUPPORT ? 'Triages support' : 'Builds changes';
    }

    public function tickets(): string
    {
        $label = $this->link->filter_label ? "Labelled {$this->link->filter_label}" : 'Any label';
        $hidden = $this->link->hiddenStatusIds();

        return $hidden === [] ? $label : $label.'. Hides '.$this->names($hidden);
    }

    public function updates(): string
    {
        $picked = $this->link->statusFor(JiraProjectLink::STAGE_PICKED_UP);
        $uat = $this->link->statusFor(JiraProjectLink::STAGE_UAT);
        $replied = $this->link->statusFor(JiraProjectLink::STAGE_COMMENT_POSTED);
        $comments = array_keys(array_filter([
            'the pull request link' => $this->link->commentsOnPullRequest(),
            'the plan' => $this->link->commentsOnPlanApproved(),
            'test steps' => $this->link->commentsTestSteps(),
        ]));

        $parts = array_filter([
            $picked ? "Suggests {$this->names([$picked])} when picked up" : null,
            $uat ? "Move to UAT sets {$this->names([$uat])}" : null,
            $replied ? "Suggests {$this->names([$replied])} after a reply" : null,
            $comments !== [] ? 'Comments with '.Arr::join($comments, ', ', ' and ') : null,
        ]);

        return $parts === [] ? 'Leaves tickets as they are' : implode('. ', $parts);
    }

    public function pickup(): string
    {
        if (! $this->link->picksUp()) {
            return 'People pick up tickets themselves';
        }

        $statuses = $this->link->pickupStatusIds();
        $triggers = array_filter([
            $this->link->triggersOnLabel() ? 'is labelled '.config('pilot.jira.pickup_label') : null,
            $this->link->triggersOnStatus() ? 'reaches '.($statuses === [] ? 'a status you choose' : $this->names($statuses, 'or')) : null,
        ]);

        return 'When a ticket '.implode(' or ', $triggers);
    }

    public function plansOvernight(): bool
    {
        return $this->link->plansAhead() || ($this->link->picksUp() && $this->link->pickup_overnight);
    }

    public function overnight(): string
    {
        $parts = array_filter([
            $this->link->picksUp() && $this->link->pickup_overnight ? 'tickets Pilot picks up automatically' : null,
            $this->link->plansAhead() ? "up to {$this->link->planAheadPerNight()} To Do tickets a night" : null,
        ]);

        return $parts === [] ? 'Plans straight away, at the normal price' : Str::ucfirst(implode(', and ', $parts));
    }

    /** One line for a Jira project folded away among others. */
    public function line(): string
    {
        return $this->purpose().'. '.$this->tickets().'. Automatic pick-up is '.($this->link->picksUp() ? 'on' : 'off');
    }

    /** @param  list<string>  $ids */
    private function names(array $ids, string $join = 'and'): string
    {
        $names = array_values(array_intersect_key(array_column($this->statuses ?? [], 'name', 'id'), array_flip($ids)));

        // A status Jira no longer lists, or a workflow that couldn't be read, is counted rather than left out.
        return count($names) === count($ids) ? Arr::join($names, ', ', " {$join} ") : count($ids).' '.Str::plural('status', count($ids));
    }
}
