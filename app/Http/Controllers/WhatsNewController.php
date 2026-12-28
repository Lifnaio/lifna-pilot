<?php

namespace App\Http\Controllers;

use App\Models\FeatureRequest;
use App\Services\Feedback\CurrentRelease;
use App\Services\Feedback\FeatureFeedback;
use App\Services\Feedback\PilotRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The release Pilot runs, the features people can vote on, and asking for a new one. For everyone signed in, whatever their role. */
class WhatsNewController extends Controller
{
    public function __construct(
        private readonly PilotRepository $repository,
        private readonly FeatureFeedback $feedback,
    ) {}

    public function index(Request $request, CurrentRelease $release): View
    {
        $feedback = $this->repository->isConfigured();

        return view('whats-new.index', [
            'tag' => $release->tag(),
            'commit' => $release->shortCommit(),
            'checked' => $release->checked(),
            'releases' => $release->history(),
            'feedback' => $feedback,
            'features' => $feedback ? $this->feedback->features($request->user()) : [],
            'requests' => $feedback ? FeatureRequest::where('user_id', $request->user()->id)->latest('id')->limit(5)->get() : collect(),
            'repositoryUrl' => rtrim((string) config('services.github.web_url'), '/').'/'.$this->repository->name(),
        ]);
    }

    public function vote(Request $request, int $issue): RedirectResponse
    {
        abort_unless($this->repository->isConfigured(), 404);

        return $this->feedback->vote($request->user(), $issue)
            ? redirect()->to(route('whats-new')."#feature-{$issue}")
            : redirect()->route('whats-new')->with('error', 'That feature is no longer open for votes.');
    }

    public function withdrawVote(Request $request, int $issue): RedirectResponse
    {
        abort_unless($this->repository->isConfigured(), 404);
        $this->feedback->withdrawVote($request->user(), $issue);

        return redirect()->to(route('whats-new')."#feature-{$issue}");
    }

    public function create(): View
    {
        abort_unless($this->repository->isConfigured(), 404);

        return view('whats-new.request');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->repository->isConfigured(), 404);

        $this->feedback->request($request->user(), $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
        ]));

        return redirect()->route('whats-new')->with('status', 'Thanks, your request has been sent. You can follow it here.');
    }
}
