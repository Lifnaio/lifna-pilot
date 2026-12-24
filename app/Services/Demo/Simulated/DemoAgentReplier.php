<?php

namespace App\Services\Demo\Simulated;

use Anthropic\Beta\Messages\BetaMessage;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Services\Demo\DemoClock;
use App\Services\Demo\DemoScripts;
use App\Services\Tasks\AgentQuestions;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\DesignContext;
use App\Services\Tasks\TaskDesigns;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The task agent, simulated for demonstration environments (decision A56). It writes its reply from
 * DemoScripts instead of asking Claude, then hands it to the real AgentReplier::apply(), so plans,
 * questions, check-fix approvals and ticket comments are recorded exactly as a real reply's are.
 */
class DemoAgentReplier extends AgentReplier
{
    public function reply(TaskMessage $reply): void
    {
        if ($reply->fresh()?->status !== TaskMessage::STATUS_PENDING) {
            return;
        }

        try {
            // Reading the repository and thinking, as far as anyone watching can tell.
            DemoClock::step(1.5);

            $task = $reply->task()->with('repository')->firstOrFail();
            app(TaskDesigns::class)->openPending($task);
            app(DesignContext::class)->record($task, $reply);
            [$text, $questions] = $this->compose($task, $reply);

            $content = [['type' => 'text', 'text' => $text]];
            if ($questions) {
                $content[] = ['type' => 'tool_use', 'id' => 'toolu_demo_'.Str::random(12), 'name' => AgentQuestions::TOOL, 'input' => ['questions' => $questions]];
            }

            $response = BetaMessage::fromArray([
                'id' => 'msg_demo_'.Str::random(12), 'type' => 'message', 'role' => 'assistant', 'model' => $task->chat_model ?? array_key_first(config('pilot.ai.chat_models')),
                'content' => $content, 'stop_reason' => $questions ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
                'usage' => DemoScripts::usage($text),
            ]);

            $this->apply($reply, $response, null, DemoScripts::FOOTNOTE);
        } catch (Throwable $e) {
            Log::warning('Simulated agent reply failed', ['task_id' => $reply->task_id, 'error' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()]);
            $this->fail($reply, 'The simulated agent could not reply just now. Try again in a moment.');
        }
    }

    /** @return array{0: string, 1: ?list<array<string, mixed>>} */
    private function compose(Task $task, TaskMessage $reply): array
    {
        $last = $task->messages()->where('id', '<', $reply->id)->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first();
        $external = (string) $last?->external_id;
        $plans = $task->plans()->count();
        $latest = $task->plans()->reorder('version', 'desc')->first();

        if ($last?->isFromGitHub() && str_starts_with($external, 'checks:')) {
            return [DemoScripts::fixChecksReply($task, (string) $last->body), null];
        }

        if ($last?->isFromGitHub() && str_starts_with($external, 'review:')) {
            return [DemoScripts::planReply($task, $plans + 1, 'Answers the review: '.Str::limit(Str::squish(strip_tags((string) $last->body)), 160)), null];
        }

        if ($task->isTriage()) {
            return ["I've read the ticket and drafted a reply for Jira.\n\n<jira_comment>\nThanks for reporting this. We've reproduced it and a fix is planned for the next release. We'll update this ticket when it's live.\n</jira_comment>", null];
        }

        if ($task->takesCommentInsteadOfPlan() && $task->status === Task::STATUS_PLANNING) {
            return ["Here's a comment for the ticket instead of the plan.\n\n<jira_comment>\nWe've looked into this and it doesn't need a code change.\n\nIf that doesn't cover what you need, tell us here what is missing and we'll plan it separately.\n</jira_comment>", null];
        }

        if (! app(WorkflowService::class)->settingsFor($task)->build) {
            $revise = $plans > 0 && $last && ($latest?->status === TaskPlan::STATUS_CHANGES_REQUESTED || (DemoScripts::asksForChange($last) && $latest?->status === TaskPlan::STATUS_PROPOSED));

            return match (true) {
                $plans === 0 => [DemoScripts::investigationReply($task), null],
                $revise => [DemoScripts::investigationReply($task, $plans + 1, Str::ucfirst(Str::limit(Str::squish(Str::after((string) $last->body, ': ')), 160))), null],
                default => [DemoScripts::answer($task, (string) $last?->body), null],
            };
        }

        if ($plans === 0) {
            $asked = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->whereNotNull('questions')->exists();

            if (! $asked && $task->source === Task::SOURCE_MANUAL && mb_strlen((string) $task->description) < 140) {
                $ask = DemoScripts::questions($task);

                return [$ask['text'], $ask['questions']];
            }

            return [DemoScripts::planReply($task, 1), null];
        }

        // Fix and push is the go-ahead for a small follow-up (A35), never a material change that needs a fresh approval.
        if ($last?->fix_and_push) {
            return $task->hasFailingChecks()
                ? [DemoScripts::fixChecksReply($task, (string) $last->body), null]
                : [Str::of(DemoScripts::planReply($task, $plans + 1, Str::ucfirst(Str::limit(Str::squish((string) $last->body), 160))))
                    ->replaceFirst('Here is plan v'.($plans + 1).'.', 'You pressed Fix and push, so here is plan v'.($plans + 1).', which counts as approved. I\'ll push it to the pull request now.')
                    ->replaceLast("\n\nApprove it, ask for changes, or ask someone else to review it.", '')->toString(), null];
        }

        if ($last && ($latest?->status === TaskPlan::STATUS_CHANGES_REQUESTED || (DemoScripts::asksForChange($last) && ($latest?->status === TaskPlan::STATUS_PROPOSED || $task->hasOpenPullRequest())))) {
            // Asked for after the plan was approved and built: the story says whether that goes beyond the plan.
            $material = $task->hasOpenPullRequest() && $latest?->status === TaskPlan::STATUS_APPROVED;

            return [DemoScripts::planReply($task, $plans + 1, Str::ucfirst(Str::limit(Str::squish(Str::after((string) $last->body, ': ')), 160)), $material), null];
        }

        return [DemoScripts::answer($task, (string) $last?->body), null];
    }
}
