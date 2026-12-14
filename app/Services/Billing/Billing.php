<?php

namespace App\Services\Billing;

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class Billing
{
    public const SUBSCRIPTION = 'default';

    public const INTERVALS = ['monthly', 'yearly'];

    public function enabled(): bool
    {
        return (bool) config('pilot.billing.enabled');
    }

    public function onTeamPlan(Organisation $organisation): bool
    {
        return $organisation->subscribed(self::SUBSCRIPTION);
    }

    /** Starter limits apply only where billing is on and the team isn't paying. */
    public function limited(Organisation $organisation): bool
    {
        return $this->enabled() && ! $this->onTeamPlan($organisation);
    }

    public function paidSeats(Organisation $organisation): int
    {
        return $organisation->members()
            ->wherePivotIn('role', array_map(fn (OrganisationRole $role) => $role->value, OrganisationRole::paidSeats()))
            ->count();
    }

    public function tasksThisMonth(Organisation $organisation): int
    {
        // Deleted tasks still count, so deleting one doesn't hand back an allowance the AI already used.
        return DB::table('tasks')
            ->join('projects', 'projects.id', '=', 'tasks.project_id')
            ->where('projects.organisation_id', $organisation->id)
            ->where('tasks.created_at', '>=', now()->startOfMonth())
            ->count();
    }

    /** @return array<string, array{used: int, limit: int}> */
    public function starterUsage(Organisation $organisation): array
    {
        $limits = config('pilot.billing.starter');

        return [
            'projects' => ['used' => $organisation->projects()->count(), 'limit' => (int) $limits['projects']],
            'paid_seats' => ['used' => $this->paidSeats($organisation) + $this->pendingPaidInvitations($organisation), 'limit' => (int) $limits['paid_seats']],
            'tasks' => ['used' => $this->tasksThisMonth($organisation), 'limit' => (int) $limits['tasks_per_month']],
        ];
    }

    public function assertCanAddProject(Organisation $organisation): void
    {
        $this->assertWithin($organisation, 'projects', 'Starter includes '.$this->limit('projects').' project. Move to the Team plan to add more.');
    }

    public function assertCanStartTask(Organisation $organisation): void
    {
        $this->assertWithin($organisation, 'tasks', 'This team has used its '.$this->limit('tasks_per_month').' Starter tasks this month. An owner can move to the Team plan under Billing.');
    }

    /** Only owners, admins and developers take a seat, so reviewers and viewers can always be added. */
    public function assertCanAddSeat(Organisation $organisation, OrganisationRole $role, ?OrganisationRole $current = null): void
    {
        if (! $role->isPaidSeat() || $current?->isPaidSeat()) {
            return;
        }

        $this->assertWithin($organisation, 'paid_seats', 'Starter includes '.$this->limit('paid_seats').' owners, admins and developers. Add them as reviewers or viewers, or move to the Team plan.');
    }

    /** The reason a team can't start new tasks right now, for screens that start them without a click. */
    public function taskBlockReason(Organisation $organisation): ?string
    {
        try {
            $this->assertCanStartTask($organisation);
        } catch (PlanLimitReached $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function checkoutUrl(Organisation $organisation, User $actor, string $interval): string
    {
        $checkout = $organisation->newSubscription(self::SUBSCRIPTION, config("pilot.billing.prices.{$interval}"))
            ->quantity(max(1, $this->paidSeats($organisation)))
            ->collectTaxIds()
            ->checkout([
                'success_url' => route('settings.billing', ['checkout' => 'done']),
                'cancel_url' => route('settings.billing'),
                'customer_update' => ['name' => 'auto', 'address' => 'auto'],
                'metadata' => ['started_by' => $actor->id],
            ]);

        return $checkout->url;
    }

    public function portalUrl(Organisation $organisation): string
    {
        return $organisation->billingPortalUrl(route('settings.billing'));
    }

    /** Stripe bills for the seats a team has now; changes are prorated on the next invoice. */
    public function syncSeats(Organisation $organisation): void
    {
        if (! $this->enabled() || ! ($subscription = $organisation->subscription(self::SUBSCRIPTION)) || $subscription->ended()) {
            return;
        }

        $seats = max(1, $this->paidSeats($organisation));

        if ($subscription->quantity !== $seats) {
            $subscription->updateQuantity($seats);
        }
    }

    private function assertWithin(Organisation $organisation, string $key, string $message): void
    {
        if (! $this->limited($organisation)) {
            return;
        }

        ['used' => $used, 'limit' => $limit] = $this->starterUsage($organisation)[$key];

        if ($used >= $limit) {
            throw new PlanLimitReached($message);
        }
    }

    private function limit(string $key): int
    {
        return (int) config("pilot.billing.starter.{$key}");
    }

    private function pendingPaidInvitations(Organisation $organisation): int
    {
        return $organisation->invitations()->pending()
            ->whereIn('role', array_map(fn (OrganisationRole $role) => $role->value, OrganisationRole::paidSeats()))
            ->count();
    }
}
