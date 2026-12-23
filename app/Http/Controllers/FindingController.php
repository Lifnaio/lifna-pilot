<?php

namespace App\Http\Controllers;

use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\MonitoringCategory;
use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Monitoring\Finding;
use App\Services\Monitoring\FindingFilters;
use App\Services\Monitoring\MonitoredSite;
use App\Services\Monitoring\Monitoring;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/** The findings inbox and one finding, whichever check or test raised it. */
class FindingController extends Controller
{
    public const PER_PAGE = 50;

    public function __construct(private readonly CurrentOrganisation $current, private readonly Monitoring $monitoring) {}

    public function index(Request $request): View
    {
        $organisation = $this->organisation($request);
        $filters = FindingFilters::from($request);
        $all = $this->monitoring->findings($organisation, $request->user());
        $findings = $filters->apply($all);

        return view('monitoring.findings', [
            'filters' => $filters,
            'options' => self::options($all, $this->monitoring->sites($organisation, $request->user()), $this->monitoring->repositories($organisation), $this->monitoring->maySee($organisation, $request->user(), MonitoringCategory::Business)),
            'total' => $findings->count(),
            'findings' => $findings->take(self::PER_PAGE),
            'actions' => $findings->take(self::PER_PAGE)->map(fn (Finding $finding) => $this->monitoring->actions($finding, $organisation, $request->user())),
            'any' => $all->isNotEmpty(),
        ]);
    }

    public function show(Request $request, string $finding): View|RedirectResponse
    {
        $organisation = $this->organisation($request);
        $found = $this->monitoring->find($organisation, $request->user(), $finding) ?? abort(404);

        // Each finding has one address, in the section it belongs to.
        if ($request->url() !== $found->url()) {
            return redirect()->to($found->url());
        }

        $actions = $this->monitoring->actions($found, $organisation, $request->user());

        return view('monitoring.finding', [
            'finding' => $found,
            'actions' => $actions,
            'ticketProjects' => in_array('ticket', $actions, true) ? $this->monitoring->ticketProjects($found, $organisation, $request->user()) : [],
        ]);
    }

    public function act(Request $request, string $finding, string $action): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $found = $this->monitoring->find($organisation, $request->user(), $finding) ?? abort(404);
        abort_unless($organisation->roleOf($request->user())?->canCreateTasks(), 403);
        $input = $request->validate([
            'days' => ['nullable', 'integer', Rule::in([1, 7, 30])],
            'reason' => ['nullable', 'string', 'max:500'],
            'project' => ['nullable', 'string', 'max:40'],
        ]);

        try {
            $result = $this->monitoring->act($found, $action, $organisation, $request->user(), $input);
        } catch (InvalidArgumentException $e) {
            return redirect()->to($found->url())->with('error', $e->getMessage());
        } catch (LockTimeoutException) {
            return redirect()->to($found->url())->with('error', 'Someone else is changing this finding. Try again in a moment.');
        }

        return isset($result['task'])
            ? redirect()->route('projects.tasks.show', [$result['task']->project_id, $result['task']])->with('status', $result['message'])
            : redirect()->to($found->url())->with('status', $result['message']);
    }

    /**
     * The choices each filter offers, from what this person can see.
     *
     * @param  Collection<string, Finding>  $findings
     * @param  Collection<string, MonitoredSite>  $sites
     * @return array<string, array<int|string, string>>
     */
    public static function options(Collection $findings, Collection $sites, Collection $repositories, bool $business): array
    {
        return [
            'site' => $sites->map(fn (MonitoredSite $site) => $site->name)->sort()->all(),
            'repository' => $repositories->mapWithKeys(fn ($repository) => [$repository->id => $repository->full_name])->all(),
            'environment' => $sites->flatMap(fn (MonitoredSite $site) => $site->environments)->concat($findings->pluck('environment'))->filter()->unique()->sort()->mapWithKeys(fn (string $name) => [$name => $name])->all(),
            'category' => collect(MonitoringCategory::cases())->reject(fn (MonitoringCategory $category) => ! $business && $category === MonitoringCategory::Business)->mapWithKeys(fn (MonitoringCategory $category) => [$category->value => $category->label()])->all(),
            'severity' => collect(FindingSeverity::cases())->mapWithKeys(fn (FindingSeverity $severity) => [$severity->value => $severity->label()])->all(),
            'status' => ['active' => 'Needs work', ...collect(FindingStatus::cases())->mapWithKeys(fn (FindingStatus $status) => [$status->value => $status->label()])->all(), 'all' => 'Any status'],
            'period' => FindingFilters::PERIODS,
            'sort' => FindingFilters::SORTS,
        ];
    }

    private function organisation(Request $request): Organisation
    {
        return $this->current->for($request->user()) ?? abort(404);
    }
}
