<?php

namespace App\Http\Controllers;

use App\Enums\FindingStatus;
use App\Enums\MonitoringCategory;
use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Monitoring\Finding;
use App\Services\Monitoring\Monitoring;
use App\Services\Testing\Suites;
use App\Services\Testing\Testing;
use App\Services\Testing\TestRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Testing: automated suites, their runs and the regressions they find. Browser journeys have their own controller. */
class TestingController extends Controller
{
    public const PER_PAGE = 50;

    public function __construct(private readonly CurrentOrganisation $current, private readonly Testing $testing, private readonly Monitoring $monitoring) {}

    public function overview(Request $request): View
    {
        $organisation = $this->organisation($request);
        $user = $request->user();
        $runs = $this->testing->runs($organisation, $user);

        return view('testing.overview', [
            'available' => $this->testing->available(),
            'runs' => $runs,
            // The latest result of each suite and journey: an old failure that has passed since isn't a problem now.
            'latest' => $runs->unique(fn (TestRun $run) => $run->journey ?? $run->repository->id.$run->suite.$run->name),
            'journeys' => $this->testing->journeys($organisation, $user),
            'suites' => $this->testing->suites($organisation, $user),
            'regressions' => $this->regressions($organisation, $request)->filter(fn (Finding $finding) => $finding->status->isActive()),
            'manual' => $this->testing->manual($organisation),
        ]);
    }

    public function suites(Request $request): View
    {
        $organisation = $this->organisation($request);

        return view('testing.suites', [
            'kinds' => Suites::all(),
            'suites' => collect($this->testing->suites($organisation, $request->user()))->groupBy(fn (array $suite) => $suite['repository']->full_name),
            'available' => $this->testing->available(),
            'canManage' => $request->user()->can('manageIntegrations', $organisation),
        ]);
    }

    public function updateSuite(Request $request, string $suite): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageIntegrations', $organisation);
        $found = collect($this->testing->suites($organisation, $request->user()))->firstWhere('key', $suite) ?? abort(404);

        $values = $request->validate([
            'enabled' => ['required', 'boolean'],
            'trigger' => ['required', Rule::in(array_keys(Suites::TRIGGERS))],
            'timeout' => ['required', 'integer', 'between:1,60'],
            'required' => ['required', 'boolean'],
        ]);
        $this->testing->saveSuite($organisation, $request->user(), $suite, ['enabled' => (bool) $values['enabled'], 'trigger' => $values['trigger'], 'timeout' => (int) $values['timeout'], 'required' => (bool) $values['required']]);

        return redirect()->to(route('testing.suites').'#suite-'.$suite)->with('status', $found['name'].' saved.');
    }

    public function runs(Request $request): View
    {
        $organisation = $this->organisation($request);
        $runs = $this->testing->runs($organisation, $request->user());
        ['status' => $status, 'suite' => $suite, 'repository' => $repository, 'journey' => $journey] = collect(['status', 'suite', 'repository', 'journey'])
            ->mapWithKeys(fn (string $key) => [$key => is_string($value = $request->query($key)) ? $value : ''])->all();
        $status = array_key_exists($status, TestRun::STATUSES) ? $status : null;
        $suite = array_key_exists($suite, Suites::all()) ? $suite : null;
        $repository = ctype_digit($repository) ? (int) $repository : null;
        $journey = $journey !== '' ? $journey : null;

        return view('testing.runs', [
            'runs' => $runs->filter(fn (TestRun $run) => ($status === null || $run->status === $status) && ($suite === null || $run->suite === $suite)
                && ($repository === null || $run->repository->id === $repository) && ($journey === null || $run->journey === $journey))->take(self::PER_PAGE),
            'any' => $runs->isNotEmpty(),
            'chosen' => ['status' => $status, 'suite' => $suite, 'repository' => $repository],
            'suites' => $runs->pluck('suite')->unique()->mapWithKeys(fn (string $key) => [$key => Suites::label($key)])->sort(),
            'repositories' => $runs->pluck('repository.full_name', 'repository.id')->sort(),
            'available' => $this->testing->available(),
        ]);
    }

    public function run(Request $request, string $run): View
    {
        $organisation = $this->organisation($request);
        $runs = $this->testing->runs($organisation, $request->user());
        $found = $runs->get($run) ?? abort(404);
        $finding = $found->details['finding'] ?? $found->details['visual']['finding'] ?? null;

        return view('testing.run', [
            'run' => $found,
            'previous' => $found->previous ? $runs->get($found->previous) : null,
            'finding' => $finding ? $this->monitoring->find($organisation, $request->user(), $finding) : null,
        ]);
    }

    public function regressionsIndex(Request $request): View
    {
        $regressions = $this->regressions($this->organisation($request), $request);

        return view('testing.regressions', [
            'open' => $regressions->filter(fn (Finding $finding) => $finding->status->isActive()),
            'closed' => $regressions->reject(fn (Finding $finding) => $finding->status->isActive()),
            'available' => $this->testing->available(),
            'resolved' => FindingStatus::Resolved,
        ]);
    }

    /** @return Collection<string, Finding> */
    private function regressions(Organisation $organisation, Request $request): Collection
    {
        return $this->monitoring->findings($organisation, $request->user())->filter(fn (Finding $finding) => $finding->category === MonitoringCategory::Testing)
            ->sortBy(fn (Finding $finding) => [$finding->severity->rank(), -$finding->lastSeen->getTimestamp()]);
    }

    private function organisation(Request $request): Organisation
    {
        return $this->current->for($request->user()) ?? abort(404);
    }
}
