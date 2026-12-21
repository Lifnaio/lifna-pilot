@php
    $money = fn (int|float $pounds) => '£'.number_format($pounds, floor($pounds) == $pounds ? 0 : 2);
    $start = $canRegister ? route('register') : route('login');
    $team = $canRegister ? route('register', ['account' => 'team']) : route('login');
    $nav = [
        ['How it works', route('home').'#how-it-works', false],
        ['Teams', route('home').'#teams', false],
        ['Security', 'https://lifna.io/security-updates/', false],
        ['Self-host', route('home').'#self-host', false],
        ['Pricing', route('pricing'), true],
    ];
    // Plans and limits come from config/pilot.php, the same values the app enforces.
    $tiers = [
        ['name' => 'Starter', 'price' => 'Free', 'per' => 'managed by Lifna', 'list' => [
            $starter['projects'].' repository '.\Illuminate\Support\Str::plural('group', $starter['projects']),
            'Up to '.$starter['paid_seats'].' owners, admins or developers',
            $starter['tasks_per_month'].' new tasks a month',
            'Bring your own AI provider key',
        ], 'cta' => [$canRegister ? 'Start free' : 'Sign in', $start]],
        ['name' => 'Team', 'price' => $money($seatPrice['monthly']), 'per' => 'a seat a month, or '.$money($seatPrice['yearly']).' a seat a month paid yearly', 'featured' => true, 'list' => [
            'Unlimited repositories and tasks',
            'Owners, admins and developers are seats',
            'Reviewers and viewers are free, so clients can approve plans at no cost',
            'Team roles and an audit trail of every decision',
        ], 'cta' => [$canRegister ? 'Start a team' : 'Sign in', $team]],
        ['name' => 'Self-hosted', 'price' => 'Free', 'per' => 'Apache-2.0, run by you', 'list' => [
            'No plans and no artificial limits',
            'Your servers and your AI keys',
            'In development; early access once the install guide is verified',
        ], 'cta' => ['Read the code', 'https://github.com/Lifnaio/lifna-pilot']],
    ];
    $faq = [
        ['Who needs a seat?', 'Owners, admins and developers. Reviewers and viewers are free.'],
        ['What does AI cost?', 'You pay Anthropic directly with your own key, at their prices. Pilot shows what each task cost and adds no mark-up.'],
        ['Is self-hosted Pilot limited?', 'No. Plans and limits only apply to Pilot managed by Lifna.'],
        ['Are prices in pounds?', 'Yes, plus VAT where it applies. Teams start on Starter and can upgrade at any time.'],
    ];
@endphp
<x-marketing.layout
    :assets="['resources/css/app.css', 'resources/js/app.js']"
    product="Pilot"
    title="Lifna Pilot pricing: free to start, unlimited self-hosted"
    description="Managed Pilot starts free with your own AI key. Team is {{ $money($seatPrice['monthly']) }} a seat a month; reviewers and viewers are free. Self-hosted Pilot has no limits."
    :nav="$nav"
    :sign-in="route('login')"
    :cta="$canRegister ? ['Start free', route('register')] : null"
    :footer-links="[['Privacy', route('privacy')], ['Source code', 'https://github.com/Lifnaio/lifna-pilot'], ['Cloud', 'https://cloud.lifna.io']]"
>
    <x-slot:head>
        <meta property="og:locale" content="en_GB">
        <meta name="twitter:card" content="summary">
    </x-slot:head>

    <x-marketing.hero
        eyebrow="Pricing · Pilot managed by Lifna"
        title="Managed Pilot from free. Self-hosted Pilot with no limits."
        lead="Prices below are for Pilot run by Lifna. Every plan uses your own AI provider key, with no mark-up on AI. Self-hosted Pilot is the same open-source software with no artificial limits."
    >
        <x-slot:actions>
            <x-lifna::button size="lg" :href="$start">{{ $canRegister ? 'Start free' : 'Sign in' }}</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" href="https://lifna.io/managed-or-self-hosted/">Managed or self-hosted</x-lifna::button>
        </x-slot:actions>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="plans" title="Plans">
        <x-marketing.tiers :items="$tiers" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.layout>
