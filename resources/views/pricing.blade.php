@php
    $money = fn (int|float $pounds) => '£'.number_format($pounds, floor($pounds) == $pounds ? 0 : 2);
    $start = $canRegister ? route('register') : route('login');
    $nav = [
        ['How it works', route('home').'#how-it-works', false],
        ['Connections', route('home').'#connections', false],
        ['Workflows', route('home').'#workflows', false],
        ['Teams', route('home').'#teams', false],
        ['Self-host', route('home').'#self-host', false],
        ['Pricing', route('pricing'), true],
    ];
    $faq = [
        ['Who needs a seat?', 'Owners, admins and developers. Reviewers and viewers are free on every plan.'],
        ['What is an active repository?', 'A repository connected to your team in Pilot, as listed under Repositories, whatever state its tasks are in. Removing one from Pilot frees its place; the repository on GitHub or GitLab is untouched and its finished tasks stay readable.'],
        ['What does AI cost?', 'You pay Anthropic directly with your own key, at their prices. Pilot shows what each task cost and adds no mark-up.'],
        ['Is self-hosted Pilot limited?', 'No. Plans and limits only apply to Pilot managed by Lifna.'],
        ['Can I install it in production today?', 'You can run it from source now to evaluate it. The production install guide, signed releases and an update process are still in development, so we do not yet recommend self-hosting for production.'],
        ['Are prices in pounds?', 'Yes, plus VAT where it applies. Teams start on Starter and can upgrade at any time.'],
    ];

    if ($trialDays) {
        array_unshift($faq, ['How does the free trial work?', 'Sign up, then start the trial from the reminder in Pilot or the billing page. Your team has the Team plan for '.$trialDays.' days, with no card. When it ends, choose the Team plan or carry on with Starter: nothing is deleted, and nothing is charged unless you choose to pay. Each team can have one trial, before its first Team plan.'.($launchOffer ? ' The go-live offer still applies afterwards if you choose Team before it closes.' : '')]);
    }

    if ($launchOffer) {
        $intro = $launchOffer->seatPrice();
        array_unshift($faq, ['How does the go-live offer work?', 'Choose the Team plan by '.$launchOffer->endsOn()->format('j F Y').' and each seat is '.$money($intro['monthly']).' a month, or '.$money($intro['yearly']).' a month paid yearly, for your first '.$launchOffer->months().' months. After that it is '.$money($seatPrice['monthly']).', or '.$money($seatPrice['yearly']).' paid yearly. It applies to a team\'s first Team plan, checkout adds it for you, and you can cancel before the price changes.']);
    }
@endphp
<x-marketing.layout
    :assets="['resources/css/app.css', 'resources/js/app.js']"
    product="Pilot"
    title="Lifna Pilot pricing: free to start, unlimited self-hosted"
    description="Managed Pilot starts free with your own AI key. Team is {{ $money($seatPrice['monthly']) }} a seat a month; reviewers and viewers are free. Self-hosted Pilot has no limits."
    :nav="$nav"
    :sign-in="route('login')"
    :legal="\App\Services\Legal\CompanyDetails::line()"
    :cta="$canRegister ? ['Start free', route('register')] : null"
    :footer-links="[['Pricing', route('pricing')], ['Terms', route('terms')], ['Privacy', route('privacy')], ['Source code', 'https://github.com/Lifnaio/lifna-pilot'], ['Cloud', 'https://cloud.lifna.io']]"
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
        @include('partials.plans')
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.layout>
