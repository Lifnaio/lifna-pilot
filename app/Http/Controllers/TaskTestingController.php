<?php

namespace App\Http\Controllers;

use App\Models\JiraProjectLink;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\TaskTesting;
use App\Services\Tasks\TestSteps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskTestingController extends Controller
{
    public function __construct(private readonly TaskTesting $testing, private readonly JiraFollowThrough $jira) {}

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        $data = $request->validate(['tester_id' => ['required', 'integer'], 'email' => ['sometimes', 'boolean'], 'move_to_uat' => ['sometimes', 'boolean'], 'post_notes' => ['sometimes', 'boolean'], 'assign_ticket' => ['sometimes', 'boolean']]);
        $tester = User::find($data['tester_id']);
        // Changing the ticket is the same people's call as the Move to UAT button: those who approve plans (A46).
        $changesTicket = $request->user()->can('approvePlan', $project);
        $moveToUat = $changesTicket && $request->boolean('move_to_uat') && $this->jira->canMoveToUat($task);

        try {
            if (! $tester) {
                throw new InvalidArgumentException('That person can\'t sign off testing on this team.');
            }
            $this->testing->request($task, $request->user(), $tester, email: $request->boolean('email', true));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $ticket = $changesTicket
            ? $this->jira->handToTester($task, $request->user(), $tester, $moveToUat, $request->boolean('post_notes'), $request->boolean('assign_ticket'))
            : ['notes' => null, 'assigned' => null];

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#testing')->with('status', trim(($tester->is($request->user())
            ? 'Over to you: test it, then record the result here.'
            : "{$tester->name} has been asked to test it.".($request->boolean('email', true) && $tester->email_testing_requests ? ' They\'ve been emailed.' : ' They\'ll see it under Needs you.'))
            .($moveToUat ? ' The ticket is on its way to UAT: the Jira updates line shows how it went.' : '')
            .match (true) {
                $ticket['notes'] === 'sent' && $ticket['assigned'] => " The testing notes are on {$task->external_id}, and it's assigned to them in Jira.",
                $ticket['notes'] === 'sent' => " The testing notes are on {$task->external_id}.",
                $ticket['notes'] === 'waiting' => " An earlier attempt may still be posting the testing notes to {$task->external_id}. Check back in two minutes.",
                $ticket['notes'] === 'failed' => " The testing notes didn't reach {$task->external_id}".($ticket['assigned'] === false ? ", so it isn't assigned to them yet" : '').'. You can retry from the conversation.',
                (bool) $ticket['assigned'] => " {$task->external_id} is assigned to them in Jira.",
                default => '',
            }
            .($ticket['assigned'] === false && $ticket['notes'] !== 'failed' ? " {$task->external_id} couldn't be assigned to them in Jira. The conversation says why." : '')));
    }

    public function record(Request $request, Project $project, Task $task, TaskTestRun $run): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        abort_unless($run->task_id === $task->id && $task->project_id === $project->id, 404);
        $data = $request->validate(['result' => ['required', 'in:passed,failed'], 'note' => ['nullable', 'string', 'max:5000'], 'post_result' => ['sometimes', 'boolean'],
            'steps_plan' => ['nullable', 'integer'], 'steps' => ['sometimes', 'array', 'max:100'], 'steps.*' => ['integer', 'min:0']]);

        // From the plan the page showed, so ticks never land on steps a newer plan changed.
        $steps = TestSteps::ticked($task->plans()->whereKey($data['steps_plan'] ?? 0)->value('test_steps'), $data['steps'] ?? []);

        try {
            $this->testing->record($run, $request->user(), $data['result'] === 'passed', $data['note'] ?? null, $steps);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        // A page from before the box existed says nothing either way, so nothing is sent and nothing is held back.
        $offered = $request->has('post_result') && $this->jira->canPostTestResult($task);
        $posts = $offered && $request->boolean('post_result');
        $posted = $posts ? $this->jira->postTestResult($run->fresh(), $request->user()) : null;
        if ($offered && ! $posts) {
            $this->jira->keepTestResult($run, $request->user());
        }
        // After the result, so whoever Jira tells about the move finds the reason on the ticket.
        if ($data['result'] === 'passed') {
            $this->jira->reached($task->fresh(), JiraProjectLink::STAGE_TESTED);
        }

        return redirect()->route('projects.tasks.show', [$project, $task])->with($posts && $posted !== true ? 'warning' : 'status', ($data['result'] === 'passed'
            ? 'Testing passed. It\'s recorded against the commit you tested.'
            : 'Testing failed. Your note has gone to Pilot, which will plan a fix.')
            .match (true) {
                ! $posts => '',
                $posted === true => " The result is on {$task->external_id} too.",
                $posted === false => " It didn't reach {$task->external_id}. The conversation says why.",
                default => " Jira hasn't confirmed the comment on {$task->external_id} yet. Check back in two minutes.",
            });
    }
}
