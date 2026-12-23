<?php

namespace App\Models\Scopes;

use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as Query;

/**
 * While a signed-in person is using the web app, hides repositories GitHub or GitLab says they can't read
 * and every task that touches one, in teams that follow their hosts' permissions (A49). It sits on the
 * models so a list, count or lookup added later is covered without remembering to ask.
 *
 * Background work (jobs, webhooks, scheduled commands) has no viewer and sees everything.
 */
class RepositoryAccessScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $viewer = RepositoryAccess::viewer();

        if ($viewer === null) {
            return;
        }

        $table = $model->getTable();

        if ($model instanceof ProjectRepository) {
            $builder->whereNotExists(fn (Query $query) => $this->restricted($query, $viewer)->whereColumn('ra_pr.id', "{$table}.id"));

            return;
        }

        if ($model instanceof Task) {
            $builder->whereNotExists(fn (Query $query) => $this->restricted($query, $viewer)->where(function (Query $on) use ($table) {
                $on->whereColumn('ra_pr.id', "{$table}.project_repository_id")
                    ->orWhereExists(fn (Query $also) => $also->selectRaw('1')->from('task_repositories as ra_tr')
                        ->whereColumn('ra_tr.task_id', "{$table}.id")
                        ->whereColumn('ra_tr.project_repository_id', 'ra_pr.id'))
                    // Taken off the task, but the conversation may still quote its code.
                    ->orWhereExists(fn (Query $removed) => $removed->selectRaw('1')->from('task_removed_repositories as ra_rr')
                        ->whereColumn('ra_rr.task_id', "{$table}.id")
                        ->whereColumn('ra_rr.project_repository_id', 'ra_pr.id'));
            }));
        }
    }

    /** Repositories (as ra_pr) in a team that follows its hosts, which this person has no current grant for. */
    private function restricted(Query $query, int $viewer): Query
    {
        return $query->selectRaw('1')
            ->from('project_repositories as ra_pr')
            ->join('projects as ra_p', 'ra_p.id', '=', 'ra_pr.project_id')
            ->join('organisations as ra_o', 'ra_o.id', '=', 'ra_p.organisation_id')
            ->where('ra_o.repository_access', RepositoryAccess::MODE_PROVIDER)
            ->whereNotExists(fn (Query $grant) => $grant->selectRaw('1')->from('repository_access as ra_g')
                ->whereColumn('ra_g.project_repository_id', 'ra_pr.id')
                ->where('ra_g.user_id', $viewer)
                ->where('ra_g.allowed', true)
                ->where('ra_g.checked_at', '>=', now()->subHours(RepositoryAccess::MAX_AGE_HOURS)));
    }
}
