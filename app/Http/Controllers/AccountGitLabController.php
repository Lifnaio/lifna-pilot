<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabConnectionService;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Any member connects their own GitLab token for the team they are working in. It proves which
 * GitLab account is theirs, which is what a team that follows GitLab's permissions asks about (A49).
 */
class AccountGitLabController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly GitLabClient $gitlab,
        private readonly GitLabConnectionService $connections,
        private readonly RepositoryAccess $access,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $organisation = $this->current->for($request->user()) ?? abort(404);

        $data = $request->validate([
            'host' => ['required', 'string', Rule::in($this->gitlab->hosts())],
            'token' => ['required', 'string', 'min:20', 'max:255'],
        ]);

        $connection = $this->connections->save($organisation, $request->user(), $data['host'], trim($data['token']));
        $this->access->identified($organisation, $request->user(), $connection->host);

        return redirect()->to(route('settings.account').'#gitlab')
            ->with('status', "GitLab token saved. Pilot knows you as {$connection->gitlab_username} on {$connection->host}.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        $organisation = $this->current->for($request->user()) ?? abort(404);
        $data = $request->validate(['host' => ['required', 'string']]);
        $connection = $this->connections->connectionFor($organisation, $request->user(), $data['host']) ?? abort(404);

        $this->connections->remove($connection, $request->user());

        return redirect()->to(route('settings.account').'#gitlab')->with('status', "Your {$connection->host} token was removed.");
    }
}
