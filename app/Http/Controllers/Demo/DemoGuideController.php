<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\User;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Demo\Simulated\DemoOutboxTransport;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The pages a demonstration environment adds (decision A56): a guide to the test accounts and
 * scenarios, the outbox where email lands, and stand-ins for the preview sites and the outside
 * pages (GitHub settings, Lifna Cloud) that Pilot would otherwise link to.
 */
class DemoGuideController extends Controller
{
    public const SCENARIOS = 'scenarios';

    public function __construct(private readonly DemoStore $store, private readonly RepositoryAccess $access) {}

    public function guide(Request $request): View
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
        ]);
    }

    /** Only the signed-in person's own mail, so a password reset link never reaches someone else. */
    public function outbox(Request $request): View
    {
        $email = strtolower($request->user()->email);
        $messages = collect($this->store->get(DemoOutboxTransport::KEY, []))
            ->filter(fn (array $message) => collect($message['to'])->contains(fn (string $to) => str_contains(strtolower($to), $email)))
            ->values();

        return view('demo.outbox', ['messages' => $messages, 'open' => $request->query('message')]);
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
            'github-install' => ['GitHub App installation', 'In a real installation this opens GitHub so an organisation owner can install the Pilot GitHub App. Here the app is already installed on Lifnaio and fernhill.'],
            'github-sign-in' => ['Sign in with GitHub', 'In a real installation this opens GitHub to link your account. Every test account that needs one already has a simulated GitHub account linked.'],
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
