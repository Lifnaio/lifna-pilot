{{-- The three plans, shared by the landing and pricing pages. Needs $starter, $seatPrice, $launchOffer (null when none is running), $trialDays (0 when there is no trial) and $canRegister. --}}
@php
    $money = fn (int|float $pounds) => '£'.number_format($pounds, floor($pounds) == $pounds ? 0 : 2);
    $start = $canRegister ? route('register') : route('login');
    $team = $canRegister ? route('register', ['account' => 'team']) : route('login');
    $intro = $launchOffer?->seatPrice();
    // Plans and limits come from config/pilot.php, the same values the app enforces.
    $tiers = [
        ['name' => 'Starter', 'price' => 'Free', 'per' => 'managed by Lifna', 'list' => [
            $starter['active_repositories'].' active '.\Illuminate\Support\Str::plural('repository', $starter['active_repositories']),
            'Up to '.$starter['paid_seats'].' owners, admins or developers',
            $starter['tasks_per_month'].' new tasks a month',
            'Reviewers and viewers are free',
            'Workflow builder and automated security updates',
        ], 'cta' => [$canRegister ? 'Start free' : 'Sign in', $start]],
        ['name' => 'Team', 'price' => $money($intro['monthly'] ?? $seatPrice['monthly']), 'per' => $intro
            ? 'a seat a month for your first '.$launchOffer->months().' months'
            : 'a seat a month, or '.$money($seatPrice['yearly']).' a seat a month paid yearly',
            'offer' => $intro ? 'Go-live offer, then '.$money($seatPrice['monthly']).' a seat a month' : null,
            'terms' => $intro ? 'Paid yearly: '.$money($intro['yearly']).' a seat a month, then '.$money($seatPrice['yearly']).'. Choose Team by '.$launchOffer->endsOn()->format('j F Y').'.' : null,
            'featured' => true, 'list' => [
                ...($trialDays ? ['Free for '.$trialDays.' days, no card needed'] : []),
            'Unlimited active repositories and tasks',
            'Owners, admins and developers are seats',
            'Reviewers and viewers are free, so clients can approve plans at no cost',
            'Everything in Starter',
        ], 'cta' => [$canRegister ? ($trialDays ? 'Try Team free' : 'Start a team') : 'Sign in', $team]],
        ['name' => 'Self-hosted', 'price' => 'Free', 'per' => 'Apache-2.0, run by you', 'list' => [
            'Free and open source, with no artificial limits',
            'Your servers and your AI keys',
            'Ready today for evaluation from source. A production install guide, signed releases and updates are in development',
        ], 'cta' => ['Read the code', 'https://github.com/Lifnaio/lifna-pilot']],
    ];
@endphp
<x-marketing.tiers :items="$tiers" />
