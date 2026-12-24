<?php

namespace App\Services\Billing;

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class Billing
{
    public const SUBSCRIPTION = 'default';

    public const INTERVALS = ['monthly', 'yearly'];

    public function __construct(
        private readonly LaunchOffer $launchOffer,
        private readonly StripeCoupons $coupons,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('pilot.billing.enabled');
    }

    /** A free plan from a super admin counts as the Team plan, with no Stripe subscription behind it. */
    public function onTeamPlan(Organisation $organisation): bool
    {
        return $this->paying($organisation) || $organisation->hasFreePlan();
    }

    public function paying(Organisation $organisation): bool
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
            // A plan-ahead task counts from the month someone picks it up, and not at all until then.
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->whereNull('tasks.planned_ahead_at')->where('tasks.created_at', '>=', now()->startOfMonth()))
                ->orWhere('tasks.picked_up_at', '>=', now()->startOfMonth()))
            ->count();
    }

    /** @return array<string, array{used: int, limit: int}> */
    public function starterUsage(Organisation $organisation): array
    {
        $limits = config('pilot.billing.starter');

        return [
            'active_repositories' => ['used' => $this->activeRepositories($organisation), 'limit' => (int) $limits['active_repositories']],
            'paid_seats' => ['used' => $this->paidSeats($organisation) + $this->pendingPaidInvitations($organisation), 'limit' => (int) $limits['paid_seats']],
            'tasks' => ['used' => $this->tasksThisMonth($organisation), 'limit' => (int) $limits['tasks_per_month']],
        ];
    }

    /** Repositories connected to the team in Pilot, whichever internal group holds them. */
    public function activeRepositories(Organisation $organisation): int
    {
        return ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'))->count();
    }

    public function assertCanAddRepository(Organisation $organisation): void
    {
        $this->assertWithin($organisation, 'active_repositories', 'Starter includes '.$this->limit('active_repositories').' active repositories. Remove one from Pilot, or move to the Team plan for unlimited repositories.');
    }

    /**
     * Connects a repository only while the team is within its plan. The team row is locked for the check and the
     * insert, so two people adding at once can't both take the last place.
     *
     * @template T
     *
     * @param  callable(): T  $add
     * @return T
     */
    public function addingRepository(Organisation $organisation, callable $add): mixed
    {
        return DB::transaction(function () use ($organisation, $add) {
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->first();
            $this->assertCanAddRepository($organisation);

            return $add();
        });
    }

    public function assertCanStartTask(Organisation $organisation): void
    {
        $this->assertWithin($organisation, 'tasks', 'This team has used its '.$this->limit('tasks_per_month').' Starter tasks this month. More are available on '.now()->addMonthNoOverflow()->startOfMonth()->format('j F').'.');
    }

    /** Only owners, admins and developers take a seat, so reviewers and viewers can always be added. */
    public function assertCanAddSeat(Organisation $organisation, OrganisationRole $role, ?OrganisationRole $current = null): void
    {
        if (! $role->isPaidSeat() || $current?->isPaidSeat()) {
            return;
        }

        $this->assertWithin($organisation, 'paid_seats', 'Starter includes '.$this->limit('paid_seats').' owners, admins and developers. Reviewers and viewers are free, so you can still add people in those roles.');
    }

    /** The reason a team can't start new tasks right now, for screens that start them without a click. */
    public function taskBlockReason(Organisation $organisation): ?string
    {
        return $this->reason(fn () => $this->assertCanStartTask($organisation));
    }

    /** Shown where repositories are added, so nobody picks one only to be refused. */
    public function repositoryBlockReason(Organisation $organisation): ?string
    {
        return $this->reason(fn () => $this->assertCanAddRepository($organisation));
    }

    /**
     * Limits that a team already exceeds, typically because it was set up before paid plans started.
     * What it has keeps working; only adding more is refused.
     *
     * @return list<string>
     */
    public function overLimits(Organisation $organisation): array
    {
        if (! $this->limited($organisation)) {
            return [];
        }

        $labels = ['active_repositories' => 'active repositories', 'paid_seats' => 'owners, admins and developers'];

        return collect($this->starterUsage($organisation))
            ->only(array_keys($labels))
            ->filter(fn (array $usage) => $usage['used'] > $usage['limit'])
            ->map(fn (array $usage, string $key) => "{$usage['used']} {$labels[$key]} (Starter includes {$usage['limit']})")
            ->values()
            ->all();
    }

    public function checkoutUrl(Organisation $organisation, User $actor, string $interval): string
    {
        $coupon = $organisation->hasDiscount() ? $organisation->stripe_coupon_id : null;
        $metadata = [];

        if ($this->launchOffer->availableTo($organisation)) {
            $coupon = $this->coupons->ensureLaunch($this->launchOffer);
            $metadata = $this->launchOffer->metadata();
        }

        $checkout = $organisation->newSubscription(self::SUBSCRIPTION, config("pilot.billing.prices.{$interval}"))
            ->quantity(max(1, $this->paidSeats($organisation)))
            ->withCoupon($coupon)
            ->withMetadata($metadata)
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

    private function reason(callable $check): ?string
    {
        try {
            $check();
        } catch (PlanLimitReached $e) {
            return $e->getMessage();
        }

        return null;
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
