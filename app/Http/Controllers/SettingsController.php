<?php

namespace App\Http\Controllers;

use App\Models\GitLabConnection;
use App\Services\CurrentOrganisation;
use App\Services\Figma\FigmaClient;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\Hosting\HostingProviders;
use App\Services\Logs\LogProviders;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The Settings index (the phone's way in) and the Integrations overview. */
class SettingsController extends Controller
{
    /** Phones get the You/Team list; from lg up the same address shows Account with the list beside it. */
    public function index(Request $request, AccountController $account): View
    {
        view()->share('settingsIndex', true);

        return $account->show($request, app(GitHubApp::class), app(GitLabClient::class), app(CurrentOrganisation::class));
    }

    /**
     * Every service Pilot can connect to for this team, with whether it is set up. Read-only: each
     * row links to the page that manages it, and only for people allowed to.
     */
    public function integrations(Request $request, CurrentOrganisation $current, GitHubApp $github, GitLabClient $gitlab, HostingProviders $hosting, LogProviders $logs, FigmaClient $figma): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);
        $admin = $request->user()->can('manageIntegrations', $organisation);

        $installations = $organisation->githubInstallations()->pluck('account_login');
        $code = [];
        if ($github->isConfigured()) {
            $code[] = ['github', 'GitHub', $installations->isEmpty() ? 'Install the Lifna Pilot app on your GitHub organisation' : 'Lifna Pilot app installed on '.$installations->join(', ', ' and '),
                $installations->isEmpty() ? 'neutral' : 'success', $installations->isEmpty() ? 'Not set up' : 'Connected', route('repositories.add')];
        }
        if ($gitlab->hosts() !== []) {
            $mine = $organisation->gitlabConnections()->where('user_id', $request->user()->id)->get();
            // An expired token still looks linked, so say so. The day it expires on is left alone, because hosts differ on when that day ends.
            $expired = $mine->filter(fn (GitLabConnection $each) => $each->expires_at?->endOfDay()->isPast())->pluck('host');
            $code[] = match (true) {
                $expired->isNotEmpty() => ['gitlab', 'GitLab', 'Your token for '.$expired->join(', ', ' and ').' has expired. Replace it to carry on.', 'warning', 'Token expired', route('settings.account').'#gitlab', false],
                $mine->isNotEmpty() => ['gitlab', 'GitLab', 'Connected as '.$mine->pluck('gitlab_username')->unique()->join(', ', ' and '), 'success', 'Connected', route('settings.account').'#gitlab', false],
                default => ['gitlab', 'GitLab', 'Each person connects their own GitLab account', 'neutral', 'Not connected', route('settings.account').'#gitlab', false],
            };
        }

        $tickets = [['jira', 'Jira', $organisation->hasJiraSite() ? $organisation->jira_site_name : 'Pick up and update Jira tickets from Pilot',
            $organisation->hasJiraSite() ? 'success' : 'neutral', $organisation->hasJiraSite() ? 'Connected' : 'Not set up', route('settings.jira'), false]];

        $design = [];
        if ($figma->isConfigured()) {
            $account = $request->user()->figmaConnection;
            $design[] = ['figma', 'Figma', $account ? "Your account is connected as {$account->name}" : 'Show designs on tasks and build from them',
                $account ? 'success' : 'neutral', $account ? 'Connected' : 'Not connected', route('settings.figma'), false];
        }

        $connected = $organisation->hostingConnections()->get()->keyBy('provider');
        $logged = $organisation->logConnections()->get()->keyBy('provider');
        $previews = [];
        foreach ($hosting->all() as $key => $provider) {
            $previews[] = [$provider->name(), $provider->name(), 'Preview sites for each task. Pilot never deploys.', $connected->has($key) ? 'success' : 'neutral', $connected->has($key) ? 'Connected' : 'Not set up', route('settings.hosting')];
        }
        foreach ($logs->all() as $key => $provider) {
            $previews[] = [$provider->name(), $provider->name(), 'Read-only search of live errors while planning', $logged->has($key) ? 'success' : 'neutral', $logged->has($key) ? 'Connected' : 'Not set up', route('settings.logs')];
        }

        // GitLab and Figma belong to each person; everything else is shared by the team.
        $personal = ['gitlab', 'figma'];
        // The first field names the brand, for its logo. The last field says whether managing needs the integrations permission (hosting, logs and the GitHub app do).
        $groups = collect(['Code' => $code, 'Tickets' => $tickets, 'Design' => $design, 'Previews and logs' => $previews])
            ->map(fn (array $rows) => array_map(fn (array $row) => [...$row, 'mine' => in_array($row[0], $personal, true), 'can' => ($row[6] ?? true) === false || $admin], $rows))
            ->filter();

        return view('settings.integrations', ['organisation' => $organisation, 'groups' => $groups]);
    }
}
