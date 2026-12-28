<?php

namespace App\Services\Feedback;

use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Votes on the feature issues in Pilot's GitHub repository, and requests for new ones (decision A91). */
class FeatureFeedback
{
    public function __construct(
        private readonly PilotRepository $repository,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Features people can vote on, most wanted first. Only totals: who voted is never shown.
     *
     * @return list<array{number: int, title: string, summary: string, url: string, votes: int, voted: bool}>|null null when GitHub can't be reached
     */
    public function features(User $user): ?array
    {
        $features = $this->repository->features();

        if ($features === null) {
            return null;
        }

        $votes = $this->votes()->selectRaw('issue_number, count(*) as total')->groupBy('issue_number')->pluck('total', 'issue_number');
        $mine = $this->votes()->where('user_id', $user->id)->pluck('issue_number')->all();

        return collect($features)
            ->map(fn (array $feature) => [...$feature, 'votes' => (int) ($votes[$feature['number']] ?? 0), 'voted' => in_array($feature['number'], $mine, true)])
            ->sortBy([['votes', 'desc'], ['number', 'desc']])
            ->values()->all();
    }

    /** False when the issue isn't one people can vote on, such as one that has just closed. */
    public function vote(User $user, int $number): bool
    {
        if (! collect($this->repository->features())->contains('number', $number)) {
            return false;
        }

        $this->addVote($user->id, $number);

        return true;
    }

    public function withdrawVote(User $user, int $number): void
    {
        $this->votes()->where('user_id', $user->id)->where('issue_number', $number)->delete();
    }

    /** @param array{title: string, body: string} $data */
    public function request(User $user, array $data): FeatureRequest
    {
        $request = FeatureRequest::create(['user_id' => $user->id, 'title' => $data['title'], 'body' => $data['body']]);
        $this->audit->recordPlatform($user, 'feature.requested', $request);

        return $request;
    }

    /** Creates the issue with the wording the super admin checked, never the person's own text unseen. */
    public function publish(User $admin, FeatureRequest $request, string $title, string $body): void
    {
        $this->decide($request, function (FeatureRequest $request) use ($admin, $title, $body) {
            try {
                $issue = $this->repository->createFeature($title, $body);
            } catch (Throwable $e) {
                report($e);
                throw ValidationException::withMessages(['title' => 'GitHub didn\'t confirm the issue. Check the repository before trying again, in case it was created.']);
            }

            $this->added($admin, $request, $issue['number'], 'platform.feature_request_published');
        });
    }

    /** For a request that asks for something already in the queue. */
    public function link(User $admin, FeatureRequest $request, int $number): void
    {
        $this->decide($request, function (FeatureRequest $request) use ($admin, $number) {
            try {
                $exists = $this->repository->issueExists($number);
            } catch (Throwable $e) {
                report($e);
                throw ValidationException::withMessages(['issue_number' => 'GitHub couldn\'t be reached. Try again in a minute.']);
            }

            if (! $exists) {
                throw ValidationException::withMessages(['issue_number' => "There is no issue #{$number} in {$this->repository->name()}."]);
            }

            $this->added($admin, $request, $number, 'platform.feature_request_linked');
        });
    }

    public function decline(User $admin, FeatureRequest $request, ?string $reply): void
    {
        $this->decide($request, function (FeatureRequest $request) use ($admin, $reply) {
            $request->update(['status' => FeatureRequest::DECLINED, 'reply' => $reply, 'decided_at' => now()]);
            $this->audit->recordPlatform($admin, 'platform.feature_request_declined', $request);
        });
    }

    private function added(User $admin, FeatureRequest $request, int $number, string $action): void
    {
        $request->update(['status' => FeatureRequest::ADDED, 'issue_number' => $number, 'decided_at' => now()]);

        // Whoever asked for it wants it, so they start with a vote rather than having to find the issue.
        if ($request->user && ! $request->user->erased_at) {
            $this->addVote($request->user->id, $number);
        }

        $this->audit->recordPlatform($admin, $action, $request, ['issue' => $number]);
    }

    /** One decision at a time, so pressing twice or two super admins at once can't create two issues. */
    private function decide(FeatureRequest $request, callable $decision): void
    {
        $done = Cache::lock("feature-request:{$request->id}", 60)->get(function () use ($request, $decision) {
            $request->refresh();

            if ($request->status !== FeatureRequest::PENDING) {
                return false;
            }

            $decision($request);

            return true;
        });

        if (! $done) {
            throw ValidationException::withMessages(['request' => 'Someone has already dealt with this request.']);
        }
    }

    private function addVote(int $userId, int $number): void
    {
        FeatureVote::createOrFirst(['repository' => $this->repositoryKey(), 'issue_number' => $number, 'user_id' => $userId]);
    }

    /** @return Builder<FeatureVote> */
    private function votes(): Builder
    {
        return FeatureVote::query()->where('repository', $this->repositoryKey());
    }

    /** GitHub ignores case in repository names, so votes do too. */
    private function repositoryKey(): string
    {
        return strtolower($this->repository->name());
    }
}
