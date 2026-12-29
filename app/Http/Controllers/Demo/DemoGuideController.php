<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Models\OrganisationInvitation;
use App\Models\Task;
use App\Models\User;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Demo\Simulated\DemoOutboxTransport;
use App\Services\Feedback\CurrentRelease;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\Mime\Address;

/**
 * The pages a demonstration environment adds (decision A56): a guide to the test accounts and
 * scenarios, the outbox where email lands, and stand-ins for the preview sites, GitHub's own
 * install and authorise pages, and the outside pages (Lifna Cloud, Jira) that Pilot would otherwise link to.
 */
class DemoGuideController extends Controller
{
    public const SCENARIOS = 'scenarios';

    public function __construct(private readonly DemoStore $store, private readonly RepositoryAccess $access) {}

    public function guide(Request $request, CurrentRelease $release): View
    {
        $user = $request->user();
        $existing = User::query()->whereIn('email', collect(array_keys(DemoWorld::people()))->map(fn ($key) => DemoWorld::email($key)))->pluck('email')->all();
        $scenarios = collect($this->store->get(self::SCENARIOS, []))
            ->map(function (array $scenario) use ($user) {
                $task = RepositoryAccess::unrestricted(fn () => Task::with('project.organisation')->find($scenario['task_id']));
                $visible = $task && $this->access->canSeeTask($user, $task);

                return [...$scenario, 'exists' => (bool) $task, 'url' => $visible ? route('projects.tasks.show', [$task->project_id, $task->id]) : null];
            })
            // A scenario whose task was deleted isn't offered.
            ->filter(fn (array $scenario) => $scenario['exists'])->values();

        return view('demo.guide', [
            // Only accounts that are really in this database, so the guide never offers a sign-in that can't work.
            'people' => collect(DemoWorld::people())->map(fn (array $person, string $key) => [...$person, 'email' => DemoWorld::email($key)])
                ->filter(fn (array $person) => in_array($person['email'], $existing, true)),
            'me' => DemoWorld::personOf($user),
            'scenarios' => $scenarios,
            'repositories' => DemoWorld::repositories(),
            'commit' => $release->shortCommit(),
        ]);
    }

    /**
     * The signed-in person's own mail, so a password reset link never reaches someone else, plus the invitations they
     * sent: the address invited usually has no account yet, so nobody else could open the link.
     */
    public function outbox(Request $request): View
    {
        $email = strtolower($request->user()->email);
        $invited = OrganisationInvitation::query()->where('invited_by', $request->user()->id)->pluck('email')->all();
        $to = fn (array $message) => array_map(fn (string $to) => strtolower(Address::create($to)->getAddress()), $message['to']);

        $messages = collect($this->store->get(DemoOutboxTransport::KEY, []))
            ->filter(fn (array $message) => in_array($email, $to($message), true)
                || (array_intersect($to($message), $invited) !== [] && str_contains($message['text'], '/invitations/')))
            ->values();

        return view('demo.outbox', ['messages' => $messages, 'open' => $request->query('message')]);
    }

    /** The email this signed-out browser asked for, such as a password reset for an account made here. */
    public function sentHere(Request $request): View
    {
        $ids = (array) $request->session()->get(DemoOutboxTransport::SENT_HERE, []);

        return view('demo.sent-here', ['messages' => collect($this->store->get(DemoOutboxTransport::KEY, []))->whereIn('id', $ids)->values()]);
    }

    /** The simulated GitHub's install page: choose an account, then Pilot carries on as it does after the real one. */
    public function install(Request $request): View
    {
        return view('demo.github-connect', [
            'accounts' => collect(DemoWorld::installationsOf($request->user()))->map(fn (array $account, int $id) => [
                'login' => $account['login'],
                'repositories' => collect(DemoWorld::repositories())->filter(fn (array $repo) => ($repo['installation'] ?? null) === $id)->keys()->all(),
                'url' => route('github.setup', ['installation_id' => $id, 'setup_action' => 'install', 'state' => (string) $request->query('state')]),
            ])->values(),
        ]);
    }

    /** The simulated GitHub's authorise page, for connecting a team or linking an account. */
    public function authorizeApp(Request $request): View
    {
        $callback = $request->query('for') === 'team' ? 'github.callback' : 'settings.account.github.callback';
        $state = (string) $request->query('state');

        return view('demo.github-connect', [
            'accounts' => null,
            'login' => DemoWorld::identityOf($request->user())['login'],
            'approve' => route($callback, ['code' => 'demo', 'state' => $state]),
            'cancel' => route($callback, ['error' => 'access_denied', 'state' => $state]),
        ]);
    }

    public function preview(string $site, string $environment): View
    {
        $repository = collect(DemoWorld::repositories())->search(fn (array $repo) => ($repo['hosting']['site'] ?? null) === $site);
        abort_unless($repository && preg_match('/^[a-z0-9-]{1,64}$/', $environment), 404);

        return view('demo.preview', ['repository' => $repository, 'site' => DemoWorld::repositories()[$repository]['hosting']['name'], 'environment' => $environment]);
    }

    public function external(Request $request, string $kind): View
    {
        $pages = [
            'github-alert' => ['Dependabot alert', 'In a real installation this opens the security alert on GitHub. The simulated alerts are listed on the repository\'s Security page in Pilot.'],
            'github-issue' => ['GitHub issue', 'In a real installation this opens the issue on GitHub. Simulated issues can be imported from New task.'],
            'gitlab-issue' => ['GitLab issue', 'In a real installation this opens the issue on GitLab. Simulated issues can be imported from New task.'],
            'gitlab-merge-request' => ['GitLab merge request', 'In a real installation this opens the merge request on GitLab. The brochure site\'s merge requests are simulated.'],
            'lifna-environment' => ['Lifna Cloud environment', 'In a real installation this opens the environment in Lifna Cloud. Previews here are simulated and open a placeholder site.'],
            'jira-sign-in' => ['Connect Jira', 'In a real installation this opens Atlassian to connect a Jira site. The simulated Jira site is already connected.'],
        ];
        abort_unless(isset($pages[$kind]), 404);

        return view('demo.external', ['title' => $pages[$kind][0], 'text' => $pages[$kind][1], 'ref' => Str::limit((string) $request->query('ref'), 120)]);
    }
}
