<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Search\GlobalSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Results for the search at the top of every page, loaded into it by resources/js/global-search.js. */
class SearchController extends Controller
{
    public function __construct(private readonly CurrentOrganisation $current, private readonly GlobalSearch $search) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);
        $term = $this->term($request);

        return view('search.results', [
            'term' => $term,
            'tasks' => $term === '' ? ['items' => collect(), 'more' => false] : $this->search->tasks($request->user(), $organisation, $term),
            'repositories' => $this->search->repositories($organisation, $term),
            'settings' => $this->search->settings($request->user(), $organisation, $term),
        ]);
    }

    public function tickets(Request $request): View
    {
        $organisation = $this->organisation($request);
        $term = $this->term($request);

        return view('search.tickets', [
            'term' => $term,
            // One or two letters would match nearly every ticket, and each search asks Jira, GitHub and GitLab.
            'tickets' => mb_strlen($term) < 3 && ! ctype_digit(ltrim($term, '#')) ? ['items' => [], 'more' => false, 'failed' => false] : $this->search->tickets($request->user(), $organisation, $term),
        ]);
    }

    private function term(Request $request): string
    {
        $text = $request->query('q');

        return is_string($text) ? $this->search->term($text) : '';
    }

    private function organisation(Request $request): Organisation
    {
        return $this->current->for($request->user()) ?? abort(404);
    }
}
