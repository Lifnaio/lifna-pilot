<?php

namespace App\Services\Demo\Simulated;

use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Services\Demo\DemoClock;
use App\Services\Demo\DemoScripts;
use App\Services\Demo\DemoStore;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Repositories\BranchNamer;
use App\Services\Tasks\ImplementationStopped;
use App\Services\Tasks\PlanImplementer;
use App\Services\Tasks\PlanSections;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\TaskStopper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Carries out an approved plan in a demonstration environment (decision A56). It reports the same
 * progress the real implementer does (each file as it is written, then the pull request), commits
 * to the simulated Git host, opens or updates pull requests, honours Stop, and then waits for the
 * simulated CI so a failure reaches the conversation the way a real one would. No model is asked
 * and nothing leaves the server.
 */
class DemoPlanImplementer extends PlanImplementer
{
    /** Set by the seeder to make the next build fail, so a building failure is in the demonstration data. */
    public const FAIL_NEXT = 'build:fail-next';

    public function run(TaskPlan $plan, TaskMessage $progress): void
    {
        $task = $plan->task()->with('project.organisation', 'repository.installation')->first();
        // Simulated tokens for the build, as the real implementer records its own (A56: spend reports need data).
        $tokens = DemoScripts::usage((string) $plan->body, 'build');
        $usage = ['stage' => TaskMessage::STAGE_BUILD, 'model' => $task->chat_model ?? array_key_first(config('pilot.ai.chat_models')),
            'input_tokens' => $tokens['input_tokens'], 'output_tokens' => $tokens['output_tokens'],
            'cache_read_tokens' => $tokens['cache_read_input_tokens'], 'cache_write_tokens' => $tokens['cache_creation_input_tokens']];

        try {
            if (app(DemoStore::class)->get(self::FAIL_NEXT)) {
                throw new RuntimeException('Simulated build failure.');
            }

            $legs = $task->legs();
            $parts = [];

            foreach ($legs as $leg) {
                if ($legs->count() > 1 && ($leg->leg->status === Task::STATUS_MERGED || $leg->leg->implemented_plan_id === $plan->id)) {
                    continue;
                }

                // As PlanImplementer: a repository the plan leaves alone gets no pull request.
                if ($legs->count() > 1 && PlanSections::leavesAlone((string) $plan->body, $leg->repository->full_name)) {
                    $leg->leg->update(['implemented_plan_id' => $plan->id, 'status' => $leg->leg->status ?? TaskRepository::STATUS_UNCHANGED]);
                    $parts[] = "**{$leg->repository->full_name}**\n\nNothing to change here for this plan.";

                    continue;
                }

                $leg->buildingAcross = $legs->count() > 1;
                $files = $this->filesFor($plan, $leg);
                $summary = $this->implementLeg($leg, $plan, $progress, $files);
                $parts[] = $legs->count() > 1 ? "**{$leg->repository->full_name}**\n\n{$summary}" : $summary;

                if ($legs->count() > 1) {
                    $leg->leg->update(['implemented_plan_id' => $plan->id]);
                }
            }

            if ($legs->count() > 1) {
                // As PlanImplementer: the task moves to review once every repository is written.
                $fresh = $task->fresh();
                if ($fresh->status === Task::STATUS_IMPLEMENTING && $legs->contains(fn (Task $leg) => $leg->leg->fresh()->isOpen())) {
                    $fresh->status = Task::STATUS_PR_OPEN;
                }
                $fresh->settle();
            }

            $progress->fill(['status' => TaskMessage::STATUS_COMPLETE, 'body' => implode("\n\n", $parts)."\n\n".DemoScripts::FOOTNOTE, ...$usage])->save();
        } catch (ImplementationStopped) {
            $progress->refresh()->fill($usage)->save();

            return;
        } catch (Throwable $e) {
            Log::warning('Simulated implementation failed', ['task_id' => $task->id, 'error' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()]);
            $progress->fill(['status' => TaskMessage::STATUS_FAILED, 'error' => 'Pilot could not finish the change. Try again in a moment.', 'body' => null, ...$usage])->save();
            $task->update(['status' => Task::STATUS_APPROVED]);

            return;
        }

        $task->touch();
        $this->awaitChecks($task->fresh());
    }

    /** @param  list<string>  $files */
    private function implementLeg(Task $leg, TaskPlan $plan, TaskMessage $progress, array $files): string
    {
        $repository = $leg->repository;
        $followUp = $leg->hasOpenPullRequest();

        foreach ($files as $i => $path) {
            $this->stopIfAsked($progress);
            $progress->update(['body' => "Writing {$path} (".($i + 1).' of '.count($files).')']);
            DemoClock::step(0.6);
        }

        $this->stopIfAsked($progress);
        $contents = array_fill_keys($files, '');
        $list = collect($files)->map(fn ($p) => "- `{$p}`")->implode("\n");

        if ($repository->isGitLab()) {
            return $this->gitLab($leg, $plan, $progress, $contents, $followUp, $list);
        }

        $github = app(DemoGitHubApp::class);

        if ($followUp) {
            $sha = $github->commitToBranch(0, $repository->full_name, $leg->branch, $github->branchHead(0, $repository->full_name, $leg->branch), $contents, "Follow up on plan v{$plan->version}");
            $github->commentOnPullRequest(0, $repository->full_name, $leg->pull_request_number, "---\nLifna Pilot pushed ".substr($sha, 0, 7)." for follow-up plan v{$plan->version}, approved by {$plan->approverName()}.");
            $leg->update(['status' => Task::STATUS_PR_OPEN, 'checks_state' => Task::CHECKS_PENDING, 'checks_sha' => $sha, 'checks_failing' => null]);
            $leg->setApprovalsAside();

            return "I've pushed `".substr($sha, 0, 7)."` to [pull request #{$leg->pull_request_number}]({$leg->pull_request_url}) with these changes:\n\n{$list}\n\nThe checks run again on the new commit.";
        }

        $progress->update(['body' => 'Opening the pull request']);
        DemoClock::step(0.8);
        $this->stopIfAsked($progress);

        $names = app(BranchNamer::class);
        $branch = $names->branch($repository, $leg);
        $title = $names->title($repository, $leg, Str::limit($leg->title, 200));
        $base = $repository->pullRequestBase();
        $sha = $github->commitToNewBranch(0, $repository->full_name, $github->branchHead(0, $repository->full_name, $base), $branch, $contents, $title);
        $pr = $github->openPullRequest(0, $repository->full_name, $branch, $base, $title,
            DemoScripts::stories()[DemoScripts::storyKey($leg) ?? '']['summary'] ?? $leg->title, (bool) $repository->open_as_draft);

        $first = $this->isFirst($leg);
        $leg->update(['status' => Task::STATUS_PR_OPEN, 'branch' => $branch, 'pull_request_number' => $pr['number'], 'pull_request_url' => $pr['url'], 'pull_request_draft' => $pr['draft'],
            'checks_state' => Task::CHECKS_PENDING, 'checks_sha' => $sha, 'jira_comments_since' => $leg->source === Task::SOURCE_JIRA ? now() : null]);

        if ($first) {
            app(JiraFollowThrough::class)->reached($leg, JiraProjectLink::STAGE_PR_OPENED);
        }

        return "I've opened [pull request #{$pr['number']}]({$pr['url']}) on `{$branch}` with these changes:\n\n{$list}";
    }

    private function gitLab(Task $leg, TaskPlan $plan, TaskMessage $progress, array $contents, bool $followUp, string $list): string
    {
        $repository = $leg->repository;
        $gitlab = app(DemoGitLabClient::class);
        $connection = $repository->gitlabConnection;

        if ($followUp) {
            $gitlab->commit($connection, (int) $repository->gitlab_project_id, $leg->branch, null, $contents, [], "Follow up on plan v{$plan->version}");
            $leg->update(['status' => Task::STATUS_PR_OPEN]);

            return "I've pushed a commit to [merge request !{$leg->pull_request_number}]({$leg->pull_request_url}) with these changes:\n\n{$list}";
        }

        $progress->update(['body' => 'Opening the pull request']);
        DemoClock::step(0.8);

        $names = app(BranchNamer::class);
        $branch = $names->branch($repository, $leg);
        $gitlab->commit($connection, (int) $repository->gitlab_project_id, $branch, 'main', $contents, array_keys($contents), $leg->title);
        $mr = $gitlab->openMergeRequest($connection, (int) $repository->gitlab_project_id, $branch, $repository->pullRequestBase(), $names->title($repository, $leg, $leg->title), $leg->title, (bool) $repository->open_as_draft);
        $leg->update(['status' => Task::STATUS_PR_OPEN, 'branch' => $branch, 'pull_request_number' => $mr['number'], 'pull_request_url' => $mr['url'], 'pull_request_draft' => $mr['draft']]);

        return "I've opened [merge request !{$mr['number']}]({$mr['url']}) on `{$branch}` with these changes:\n\n{$list}";
    }

    /**
     * Waits for the simulated CI on every open GitHub pull request, then reads the checks the way
     * Pilot does after a check suite finishes. A failure lands in the conversation and, if the
     * workflow allows, starts Pilot's automatic fix, which runs straight after this.
     */
    private function awaitChecks(Task $task): void
    {
        $legs = $task->legs()->filter(fn (Task $leg) => $leg->hasOpenPullRequest() && ! $leg->repository->isGitLab());

        if ($legs->isEmpty()) {
            return;
        }

        DemoClock::wait(app(DemoGitHubApp::class)->checkSeconds() + 0.5);

        foreach ($legs as $leg) {
            try {
                $sha = app(DemoGitHubApp::class)->branchHead(0, $leg->repository->full_name, $leg->branch);
                app(PullRequestFeedback::class)->checkHead($leg, $sha);
            } catch (Throwable $e) {
                Log::info('Simulated checks could not be read', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @return list<string> */
    private function filesFor(TaskPlan $plan, Task $leg): array
    {
        $name = strtolower($leg->repository->full_name);
        $section = collect(PlanSections::split($plan->body)['sections'])->first(fn (array $s) => strtolower(trim($s['title'], '` ')) === $name);
        $files = $section ? PlanSections::paths($section['body']) : [];

        if ($files === [] && $plan->task->legs()->count() === 1) {
            $files = PlanSections::paths($plan->body);
        }

        return array_slice($files !== [] ? $files : DemoScripts::filesFor($leg, $leg->repository->full_name), 0, 12);
    }

    private function isFirst(Task $leg): bool
    {
        if ($leg->leg === null) {
            return true;
        }

        return TaskRepository::query()->where('task_id', $leg->id)->where('id', '!=', $leg->leg->id)->whereNotNull('pull_request_number')->doesntExist();
    }

    private function stopIfAsked(TaskMessage $progress): void
    {
        if (TaskStopper::wasStopped($progress)) {
            throw new ImplementationStopped('Stopped.');
        }
    }
}
