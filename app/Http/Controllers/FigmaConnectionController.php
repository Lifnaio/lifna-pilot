<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Models\Task;
use App\Services\CurrentOrganisation;
use App\Services\Figma\FigmaClient;
use App\Services\Figma\FigmaConnectionService;
use App\Services\Figma\FigmaException;
use App\Services\Tasks\TaskDesigns;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class FigmaConnectionController extends Controller
{
    private const SESSION_KEY = 'figma_connect';

    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly FigmaClient $figma,
        private readonly FigmaConnectionService $connections,
    ) {}

    public function show(Request $request): View
    {
        return view('settings.figma', [
            'organisation' => $this->organisation($request),
            'configured' => $this->figma->isConfigured(),
            'connection' => $this->connections->for($request->user()),
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        abort_unless($this->figma->isConfigured(), 404);
        $data = $request->validate(['task' => ['nullable', 'integer']]);

        $request->session()->put(self::SESSION_KEY, [
            'organisation_id' => $this->organisation($request)->id,
            'state' => $state = Str::random(40),
            'verifier' => $verifier = Str::random(64),
            // Connecting from a task goes back to it.
            'task_id' => isset($data['task']) ? (int) $data['task'] : null,
        ]);

        return redirect()->away($this->figma->authorizeUrl($state, $verifier));
    }

    public function callback(Request $request, TaskDesigns $designs): RedirectResponse
    {
        $pending = $request->session()->pull(self::SESSION_KEY);

        if (! $pending || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return redirect()->route('settings.figma')->with('error', 'That Figma link has expired. Start again from Pilot.');
        }

        // Read again now, so someone taken off a team while on Figma isn't sent back into its task.
        $task = $pending['task_id'] ? Task::query()->with('project')->find($pending['task_id']) : null;
        $task = $task && $request->user()->can('view', $task->project) ? $task : null;
        $back = $task ? redirect()->to(route('projects.tasks.show', [$task->project, $task])) : redirect()->route('settings.figma');

        if ($request->filled('error')) {
            return $back->with('error', 'Figma sign-in was cancelled, so nothing was connected.');
        }

        $organisation = $request->user()->organisations()->whereKey($pending['organisation_id'])->first();

        if (! $organisation || ! $request->filled('code')) {
            return $back->with('error', 'Figma did not finish the sign-in. Please try again.');
        }

        try {
            $this->connections->complete($organisation, $request->user(), (string) $request->query('code'), $pending['verifier']);
        } catch (FigmaException $e) {
            return $back->with('error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return $back->with('error', 'Figma could not be reached. Please try again.');
        }

        if ($task && $request->user()->can('chat', $task)) {
            $designs->openWith($task, $request->user());
        }

        return $back->with('status', 'Your Figma account is connected.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->connections->disconnect($this->organisation($request), $request->user());

        return redirect()->route('settings.figma')->with('status', 'Your Figma account is disconnected. Designs already on tasks stay.');
    }

    private function organisation(Request $request): Organisation
    {
        return $this->current->for($request->user()) ?? abort(404);
    }
}
