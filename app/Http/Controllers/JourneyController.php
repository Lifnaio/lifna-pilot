<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Models\Task;
use App\Services\CurrentOrganisation;
use App\Services\Monitoring\Capabilities;
use App\Services\Monitoring\Monitoring;
use App\Services\Testing\Journey;
use App\Services\Testing\PlaywrightScript;
use App\Services\Testing\Testing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/** Browser journeys: written as steps, read as a Playwright test, approved by a person, then run. */
class JourneyController extends Controller
{
    /** Rows the form offers without its script, on top of the ones filled in. */
    public const SPARE_ROWS = 2;

    public function __construct(private readonly CurrentOrganisation $current, private readonly Testing $testing, private readonly Monitoring $monitoring) {}

    public function index(Request $request): View
    {
        $organisation = $this->organisation($request);

        return view('testing.journeys.index', [
            'journeys' => $this->testing->journeys($organisation, $request->user()),
            'available' => $this->testing->available(),
            'canEdit' => $this->canEdit($request, $organisation),
        ]);
    }

    public function create(Request $request): View
    {
        $organisation = $this->editor($request);
        $description = is_string($asked = $request->query('describe')) ? mb_substr(trim($asked), 0, 500) : '';
        $suggestion = $description === '' ? null : $this->testing->suggest($description, $organisation, $request->user());

        return $this->form($request, $organisation, null, [...$this->blank(), ...($suggestion ?? [])], ['describe' => $description, 'suggested' => $suggestion !== null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organisation = $this->editor($request);
        $key = $this->testing->save($organisation, $request->user(), null, $this->values($request, $organisation));

        return redirect()->route('testing.journeys.show', $key)->with('status', 'Journey saved. Read the test, then approve it so it can run.');
    }

    public function show(Request $request, string $journey): View
    {
        $organisation = $this->organisation($request);
        $found = $this->journey($request, $organisation, $journey);

        return view('testing.journeys.show', [
            'journey' => $found,
            'script' => PlaywrightScript::for($found->toForm()),
            'runs' => $this->testing->runs($organisation, $request->user())->where('journey', $found->key)->take(10),
            'task' => $found->taskId ? Task::query()->find($found->taskId) : null,
            'canEdit' => $this->canEdit($request, $organisation),
            'canApprove' => $organisation->canApprovePlans($request->user()),
        ]);
    }

    public function edit(Request $request, string $journey): View
    {
        $organisation = $this->editor($request);
        $found = $this->journey($request, $organisation, $journey);

        return $this->form($request, $organisation, $found, $found->toForm());
    }

    public function update(Request $request, string $journey): RedirectResponse
    {
        $organisation = $this->editor($request);
        $found = $this->journey($request, $organisation, $journey);
        $this->testing->save($organisation, $request->user(), $found->key, $this->values($request, $organisation));

        return redirect()->route('testing.journeys.show', $found->key)->with('status', $found->isApproved() ? 'Journey saved. It changed, so it needs approving again before it runs.' : 'Journey saved.');
    }

    public function approve(Request $request, string $journey): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $found = $this->journey($request, $organisation, $journey);
        abort_unless($organisation->canApprovePlans($request->user()), 403);

        // The approval is for the test that was on the page, not for one somebody saved while it was being read.
        if (! hash_equals(self::fingerprint($found), (string) $request->input('version'))) {
            return back()->with('error', 'This journey changed while you were reading it. Read the new version before approving it.');
        }

        $this->testing->approve($organisation, $request->user(), $found);

        return back()->with('status', 'Approved. It can run now.');
    }

    public function run(Request $request, string $journey): RedirectResponse
    {
        $organisation = $this->editor($request);

        try {
            $run = $this->testing->run($organisation, $request->user(), $this->journey($request, $organisation, $journey));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('testing.runs.show', $run);
    }

    public function repository(Request $request, string $journey): RedirectResponse
    {
        $organisation = $this->editor($request);

        try {
            $task = $this->testing->addToRepository($organisation, $request->user(), $this->journey($request, $organisation, $journey));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$task->project_id, $task]);
    }

    public static function fingerprint(Journey $journey): string
    {
        return hash('sha256', json_encode($journey->toForm()));
    }

    private function form(Request $request, Organisation $organisation, ?Journey $journey, array $values, array $extra = []): View
    {
        return view('testing.journeys.form', [
            'journey' => $journey,
            'values' => $values,
            'sites' => $this->monitoring->sites($organisation, $request->user()),
            'describe' => '',
            'suggested' => false,
            ...$extra,
        ]);
    }

    private function blank(): array
    {
        return ['name' => '', 'description' => '', 'site' => null, 'environment' => null, 'path' => '/', 'account' => 'none', 'changes_data' => false, 'steps' => [], 'checks' => [],
            'browser' => 'chromium', 'viewport' => 'desktop', 'schedule' => 'none', 'on_deployment' => false, 'on_pull_request' => false, 'timeout' => 60, 'notify' => 'urgent'];
    }

    /** @return array<string, mixed> */
    private function values(Request $request, Organisation $organisation): array
    {
        $sites = $this->monitoring->sites($organisation, $request->user());

        // Rows left empty are spare ones, not mistakes.
        $request->merge([
            'steps' => array_values(array_filter(Arr::wrap($request->input('steps')), fn ($step) => is_array($step) && (filled($step['target'] ?? null) || filled($step['value'] ?? null)))),
            'checks' => array_values(array_filter(Arr::wrap($request->input('checks')), fn ($check) => is_array($check) && filled($check['value'] ?? null))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            // Site and environment together, so an environment the site doesn't have can't be sent.
            'target' => ['required', 'string', Rule::in($sites->flatMap(fn ($site) => array_map(fn (string $environment) => $site->key.'|'.$environment, $site->environments))->all())],
            // A path on the chosen site and nothing else: a journey must never be pointed at another host.
            'path' => ['required', 'string', 'max:300', 'regex:#^/(?![/\\\\])[^\s\\\\]*$#'],
            'account' => ['required', Rule::in(array_keys(Journey::ACCOUNTS))],
            'changes_data' => ['boolean'],
            'steps' => ['array', 'max:30'],
            'steps.*.action' => ['required', Rule::in(array_keys(Journey::ACTIONS))],
            'steps.*.target' => ['required', 'string', 'max:200'],
            'steps.*.value' => ['nullable', 'string', 'max:200'],
            'checks' => ['required', 'array', 'min:1', 'max:20'],
            'checks.*.kind' => ['required', Rule::in(array_keys(Journey::CHECKS))],
            'checks.*.value' => ['required', 'string', 'max:200'],
            'browser' => ['required', Rule::in(array_keys(Journey::BROWSERS))],
            'viewport' => ['required', Rule::in(array_keys(Journey::VIEWPORTS))],
            'schedule' => ['required', Rule::in(array_keys(Journey::SCHEDULES))],
            'on_deployment' => ['boolean'],
            'on_pull_request' => ['boolean'],
            'timeout' => ['required', 'integer', 'between:10,300'],
            'notify' => ['required', Rule::in(array_keys(Capabilities::NOTIFY))],
        ], [
            'target.*' => 'Choose a site.',
            'path.*' => 'Start with a page on this site, such as /shop.',
            'checks.required' => 'Add at least one check, so the journey can fail.',
            'steps.*.target.required' => 'Say what this step acts on, or clear the row.',
        ]);

        [$site, $environment] = explode('|', $data['target'], 2);
        $changes = (bool) ($data['changes_data'] ?? false);

        foreach ($data['steps'] ?? [] as $i => $step) {
            if ($step['action'] === 'visit' && ! preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $step['target'])) {
                throw ValidationException::withMessages(["steps.{$i}.target" => 'Go to a page on this site, such as /shop.']);
            }
        }

        if ($environment === 'Production' && ($changes || $data['account'] !== 'none')) {
            throw ValidationException::withMessages(['target' => 'A journey that signs in or changes data can\'t run on Production. Choose another environment.']);
        }

        return [
            ...Arr::only($data, ['name', 'path', 'account', 'browser', 'viewport', 'schedule', 'notify']),
            'description' => (string) ($data['description'] ?? ''), 'site' => $site, 'environment' => $environment, 'changes_data' => $changes, 'timeout' => (int) $data['timeout'],
            'on_deployment' => (bool) ($data['on_deployment'] ?? false), 'on_pull_request' => (bool) ($data['on_pull_request'] ?? false),
            'steps' => array_map(fn (array $step) => ['action' => $step['action'], 'target' => $step['target'], 'value' => (string) ($step['value'] ?? '')], $data['steps'] ?? []),
            'checks' => array_map(fn (array $check) => ['kind' => $check['kind'], 'value' => $check['value']], $data['checks']),
        ];
    }

    private function journey(Request $request, Organisation $organisation, string $key): Journey
    {
        return $this->testing->journeys($organisation, $request->user())->get($key) ?? abort(404);
    }

    private function canEdit(Request $request, Organisation $organisation): bool
    {
        return $this->testing->available() && $organisation->roleOf($request->user())?->canCreateTasks();
    }

    private function editor(Request $request): Organisation
    {
        $organisation = $this->organisation($request);
        abort_unless($this->testing->available(), 404);
        abort_unless($this->canEdit($request, $organisation), 403);

        return $organisation;
    }

    private function organisation(Request $request): Organisation
    {
        return $this->current->for($request->user()) ?? abort(404);
    }
}
