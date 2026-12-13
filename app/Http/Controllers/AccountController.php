<?php

namespace App\Http\Controllers;

use App\Services\GitHub\GitHubApp;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function show(Request $request, GitHubApp $github): View
    {
        return view('settings.account', [
            'user' => $request->user(),
            'githubAvailable' => $github->isConfigured(),
        ]);
    }
}
