<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\JiraComment;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraCommentService;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\PlanService;

/** SHOP-12 as a task with plan v1 waiting for approval, in a team whose owner has linked Atlassian. */
function rejectTeam(array $task = []): array
{
    $owner = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $owner->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $owner->id, 'title' => 'Fix VAT',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12', ...$task,
    ]);
    rejectReply($task, "Here is the plan.\n\n<plan>\nChange the VAT rate.\n</plan>");

    return [$owner, $project, $task->fresh(), $task->latestPlan()];
}

/** A finished agent reply, recorded the way AgentReplier records one. */
function rejectReply(Task $task, string $body): TaskMessage
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => $body]);
    app(JiraCommentService::class)->recordFromReply($task->fresh(), $reply) ?? app(PlanService::class)->recordFromReply($task->fresh(), $reply);

    return $reply;
}

/** Rejects the plan in favour of a comment and has the agent's reply arrive. */
function rejectForComment(User $owner, Project $project, Task $task, TaskPlan $plan): JiraComment
{
    test()->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['comment' => '1', 'reason' => 'It is a setting.']);
    $task->messages()->where('status', TaskMessage::STATUS_PENDING)->delete();
    rejectReply($task, 'Here is a comment. <jira_comment>VAT is a setting.</jira_comment>');

    return $task->jiraComments()->latest('id')->first();
}
