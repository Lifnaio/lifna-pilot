<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Services\Admin\PlatformOverview;
use App\Services\AuditLogger;
use App\Services\Billing\Billing;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlatformController extends Controller
{
    public function overview(PlatformOverview $platform): View
    {
        return view('admin.overview', ['summary' => $platform->summary()]);
    }

    public function teams(Request $request, PlatformOverview $platform): View
    {
        $search = $request->string('search')->trim()->limit(100, '')->toString();

        $personal = $request->query('show') === 'personal';

        return view('admin.teams', [
            'teams' => $platform->teams($search, $personal),
            'search' => $search,
            'personal' => $personal,
            'counts' => $platform->teamCounts(),
        ]);
    }

    public function team(Request $request, Organisation $organisation, PlatformOverview $platform, AuditLogger $audit, Billing $billing): View
    {
        // Looking inside a team is a cross-tenant read, so it lands in that team's own audit trail.
        $audit->record($organisation, $request->user(), 'platform.team_viewed', $organisation);

        $subscription = $organisation->subscription(Billing::SUBSCRIPTION);

        return view('admin.team', [
            'organisation' => $organisation,
            'team' => $platform->team($organisation),
            'billingOn' => $billing->enabled(),
            'subscription' => $subscription && ! $subscription->ended() ? $subscription : null,
        ]);
    }

    public function usage(PlatformOverview $platform): View
    {
        return view('admin.usage', ['usage' => $platform->usage()]);
    }

    public function billing(PlatformOverview $platform, Billing $billing): View
    {
        return view('admin.billing', [...$platform->billing(), 'billingOn' => $billing->enabled()]);
    }

    public function users(Request $request, PlatformOverview $platform): View
    {
        $search = $request->string('search')->trim()->limit(100, '')->toString();

        return view('admin.users', ['users' => $platform->users($search), 'search' => $search]);
    }
}
