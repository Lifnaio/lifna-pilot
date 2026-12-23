<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Models\Task;
use App\Services\Demo\DemoWorld;
use App\Services\Demo\Simulated\DemoJiraClient;
use App\Services\Tasks\JiraTicketFeedback;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The simulated Jira site of a demonstration environment (decision A56). Ticket links in Pilot open
 * here, and moving or assigning a ticket here is what Pilot sees the next time it reads the ticket.
 */
class SimulatedJiraController extends Controller
{
    public function __construct(private readonly DemoJiraClient $jira) {}

    public function index(Request $request): View
    {
        $this->authoriseSite($request);
        $tickets = collect($this->jira->tickets())->sortKeys(SORT_NATURAL);

        return view('demo.jira-index', ['tickets' => $tickets, 'people' => DemoWorld::people()]);
    }

    public function show(Request $request, string $key): View
    {
        $this->authoriseSite($request);
        $ticket = $this->ticket($key);

        return view('demo.jira-ticket', [
            'ticket' => $ticket,
            'people' => DemoWorld::people(),
            'statuses' => collect(DemoWorld::jiraStatuses())->pluck('name')->all(),
        ]);
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        $this->authoriseSite($request);
        $ticket = $this->ticket($key);
        $validated = $request->validate([
            'status' => ['required', Rule::in(collect(DemoWorld::jiraStatuses())->pluck('name')->all())],
            'assignee' => ['nullable', Rule::in(array_keys(DemoWorld::people()))],
        ]);

        $this->jira->moveTo($ticket['key'], $validated['status'], $validated['assignee'] ?? null);

        return back()->with('status', "{$ticket['key']} updated. Pilot sees the change the next time it reads the ticket.");
    }

    /** Scheduled commands don't run in a demonstration, so Pilot's check for new comments runs here (A78). */
    public function comment(Request $request, string $key, JiraTicketFeedback $feedback): RedirectResponse
    {
        $this->authoriseSite($request);
        $ticket = $this->ticket($key);
        $validated = $request->validate([
            'author' => ['required', Rule::in(array_keys(DemoWorld::people()))],
            'comment' => ['required', 'string', 'max:2000'],
        ]);

        $this->jira->commentAs($ticket['key'], $validated['author'], $validated['comment']);

        $team = Organisation::query()->where('jira_cloud_id', DemoWorld::JIRA_CLOUD_ID)->firstOrFail();
        Task::query()->where('source', Task::SOURCE_JIRA)->where('external_id', $ticket['key'])
            ->whereHas('project', fn ($query) => $query->where('organisation_id', $team->id))
            ->with('project.organisation', 'creator', 'collaborators')->get()
            ->each(function (Task $task) use ($feedback) {
                // Seeded tasks were never checked, and a first check only marks where to start reading.
                $task->jira_comments_since ?? $task->update(['jira_comments_since' => now()->subMinute()]);
                $feedback->check($task);
            });

        return back()->with('status', "Comment added to {$ticket['key']}, and Pilot has checked the ticket.");
    }

    /** The simulated site belongs to the main demo team, so only its members can open it. */
    private function authoriseSite(Request $request): void
    {
        $team = Organisation::query()->where('jira_cloud_id', DemoWorld::JIRA_CLOUD_ID)->first();
        abort_unless($team && $team->roleOf($request->user()) !== null, 404);
    }

    /** @return array<string, mixed> */
    private function ticket(string $key): array
    {
        $ticket = $this->jira->tickets()[Str::upper($key)] ?? null;
        abort_unless($ticket, 404);

        return $ticket;
    }
}
