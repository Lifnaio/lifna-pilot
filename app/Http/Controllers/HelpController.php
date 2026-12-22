<?php

namespace App\Http\Controllers;

use App\Services\Support\HelpGuides;
use App\Services\Support\SupportRequestService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HelpController extends Controller
{
    public function __construct(private readonly HelpGuides $guides) {}

    public function index(Request $request): View
    {
        $query = $request->string('q')->limit(100, '')->trim()->toString();

        return view('help.index', [
            'query' => $query,
            'groups' => $this->guides->search($query),
            'supportAvailable' => SupportRequestService::isAvailable(),
            'supportOperator' => SupportRequestService::operator(),
        ]);
    }

    public function show(string $guide): View
    {
        $found = $this->guides->find($guide);
        abort_unless($found, 404);

        return view('help.show', [
            'slug' => $guide,
            'guide' => $found,
            'guides' => $this->guides->all(),
            'page' => $this->guides->page($guide),
            'around' => $this->guides->around($guide),
            'supportAvailable' => SupportRequestService::isAvailable(),
            'supportOperator' => SupportRequestService::operator(),
        ]);
    }
}
