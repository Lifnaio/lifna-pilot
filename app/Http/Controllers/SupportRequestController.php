<?php

namespace App\Http\Controllers;

use App\Models\SupportRequest;
use App\Services\CurrentOrganisation;
use App\Services\Support\SupportRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SupportRequestController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly SupportRequestService $support,
    ) {}

    public function create(Request $request): View
    {
        $organisation = $this->current->for($request->user());

        return view('help.contact', [
            'available' => SupportRequestService::isAvailable(),
            'operator' => SupportRequestService::operator(),
            'organisation' => $organisation,
            'topics' => SupportRequest::TOPICS,
            'from' => $this->sameSiteUrl($request->query('from')),
            'recent' => $organisation
                ? SupportRequest::where('organisation_id', $organisation->id)
                    ->where('user_id', $request->user()->id)
                    ->latest('id')
                    ->limit(5)
                    ->get()
                : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(SupportRequestService::isAvailable(), 404);
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        $data = $request->validate([
            'topic' => ['required', Rule::in(array_keys(SupportRequest::TOPICS))],
            'subject' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:500'],
        ]);
        $data['page_url'] = $this->sameSiteUrl($data['page_url'] ?? null);

        $sent = $this->support->send($organisation, $request->user(), $data);

        return redirect()->route('support.create')->with(
            $sent->emailed_at ? 'status' : 'error',
            $sent->emailed_at
                ? "Thanks, your message is on its way. We'll reply to {$request->user()->email}."
                : 'Your message is saved, but the email to support could not be sent just now. Please try again later.',
        );
    }

    /** Only keeps a link back into this Pilot installation, so the form can't be used to send people elsewhere. */
    private function sameSiteUrl(?string $url): ?string
    {
        if (blank($url) || ! str_starts_with($url, rtrim(config('app.url'), '/').'/')) {
            return null;
        }

        return $url;
    }
}
