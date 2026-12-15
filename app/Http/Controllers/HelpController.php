<?php

namespace App\Http\Controllers;

use App\Services\Support\HelpGuides;
use App\Services\Support\SupportRequestService;
use Illuminate\View\View;

class HelpController extends Controller
{
    public function __construct(private readonly HelpGuides $guides) {}

    public function index(): View
    {
        return view('help.index', [
            'guides' => $this->guides->all(),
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
            'supportAvailable' => SupportRequestService::isAvailable(),
            'supportOperator' => SupportRequestService::operator(),
        ]);
    }
}
