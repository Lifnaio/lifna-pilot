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
            $starter['active_repositories'].' active '.\Illuminate\Support\Str::plural('repository', $starter['active_repositories']),
            'Up to '.$starter['paid_seats'].' owners, admins or developers',
            $starter['tasks_per_month'].' new tasks a month',
            'Reviewers and viewers are free',
            'Workflow builder and automated security updates',
        ], 'cta' => [$canRegister ? 'Start free' : 'Sign in', $start]],
        ['name' => 'Team', 'price' => $money($seatPrice['monthly']), 'per' => 'a seat a month, or '.$money($seatPrice['yearly']).' a seat a month paid yearly', 'featured' => true, 'list' => [
            'Unlimited active repositories and tasks',
            'Owners, admins and developers are seats',
            'Reviewers and viewers are free, so clients can approve plans at no cost',
            'Everything in Starter',
        ], 'cta' => [$canRegister ? 'Start a team' : 'Sign in', $team]],
        ['name' => 'Self-hosted', 'price' => 'Free', 'per' => 'Apache-2.0, run by you', 'list' => [
            'Free and open source, with no artificial limits',
            'Your servers and your AI keys',
            'Ready today for evaluation from source. A production install guide, signed releases and updates are in development',
        ], 'cta' => ['Read the code', 'https://github.com/Lifnaio/lifna-pilot']],
    ];
    $faq = [
        ['Who needs a seat?', 'Owners, admins and developers. Reviewers and viewers are free on every plan.'],
        ['What is an active repository?', 'A repository connected to your team in Pilot, as listed under Repositories, whatever state its tasks are in. Removing one from Pilot frees its place; the repository on GitHub or GitLab is untouched and its finished tasks stay readable.'],
        ['What does AI cost?', 'You pay Anthropic directly with your own key, at their prices. Pilot shows what each task cost and adds no mark-up.'],
        ['Is self-hosted Pilot limited?', 'No. Plans and limits only apply to Pilot managed by Lifna.'],
        ['Can I install it in production today?', 'You can run it from source now to evaluate it. The production install guide, signed releases and an update process are still in development, so we do not yet recommend self-hosting for production.'],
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
