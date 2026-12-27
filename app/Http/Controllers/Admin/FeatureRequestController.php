<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeatureRequest;
use App\Services\Feedback\FeatureFeedback;
use App\Services\Feedback\PilotRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class FeatureRequestController extends Controller
{
    public function __construct(
        private readonly FeatureFeedback $feedback,
        private readonly PilotRepository $repository,
    ) {}

    public function index(): View
    {
        abort_unless($this->repository->isConfigured(), 404);

        try {
            $canPublish = $this->repository->canCreateIssues();
        } catch (Throwable $e) {
            report($e);
            $canPublish = false;
        }

        return view('admin.feature-requests', [
            'pending' => FeatureRequest::with('user')->where('status', FeatureRequest::PENDING)->oldest('id')->paginate(20),
            'decided' => FeatureRequest::with('user')->where('status', '!=', FeatureRequest::PENDING)->latest('decided_at')->limit(20)->get(),
            'canPublish' => $canPublish,
            'repository' => $this->repository->name(),
        ]);
    }

    public function publish(Request $request, FeatureRequest $featureRequest): RedirectResponse
    {
        abort_unless($this->repository->isConfigured(), 404);
        $data = $request->validate(['title' => ['required', 'string', 'max:150'], 'body' => ['required', 'string', 'max:5000']]);
        $this->feedback->publish($request->user(), $featureRequest, $data['title'], $data['body']);

        return $this->done("Added to GitHub as #{$featureRequest->fresh()->issue_number}.");
    }

    public function link(Request $request, FeatureRequest $featureRequest): RedirectResponse
    {
        abort_unless($this->repository->isConfigured(), 404);
        $data = $request->validate(['issue_number' => ['required', 'integer', 'min:1', 'max:4294967295']]);
        $this->feedback->link($request->user(), $featureRequest, (int) $data['issue_number']);

        return $this->done("Linked to #{$data['issue_number']}.");
    }

    public function decline(Request $request, FeatureRequest $featureRequest): RedirectResponse
    {
        $data = $request->validate(['reply' => ['nullable', 'string', 'max:500']]);
        $this->feedback->decline($request->user(), $featureRequest, $data['reply'] ?? null);

        return $this->done('Request declined.');
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()->route('admin.feature-requests')->with('status', $message);
    }
}
