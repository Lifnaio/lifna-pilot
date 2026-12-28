<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureTermsAccepted;
use App\Models\TermsAcceptance;
use App\Services\Legal\Terms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TermsController extends Controller
{
    public function __construct(private readonly Terms $terms) {}

    public function show(Request $request): View|RedirectResponse
    {
        if (! $this->terms->mustAccept($request->user())) {
            return redirect()->route('dashboard');
        }

        return view('auth.accept-terms', [
            'acceptedBefore' => TermsAcceptance::where('user_id', $request->user()->id)->exists(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['terms_version' => ['required', 'string', 'max:20']]);

        if ($this->terms->mustAccept($request->user()) && ! $this->terms->accept($request->user(), $data['terms_version'], 'prompt')) {
            return redirect()->route('terms.accept')->with('error', 'The terms changed while this page was open. Please read the latest version.');
        }

        return redirect()->to($request->session()->pull(EnsureTermsAccepted::RETURN_TO, route('dashboard')));
    }
}
