@php
    $startUrl = $canRegister ? route('register') : route('login');
    $startLabel = $canRegister ? ($billing ? 'Start free' : 'Create an account') : 'Sign in';
    $nav = array_values(array_filter([
        ['How it works', '#how-it-works', false],
        ['Teams', '#teams', false],
        ['Security', 'https://lifna.io/security-updates/', false],
        ['Self-host', '#self-host', false],
        $billing ? ['Pricing', '#plans', false] : null,
    ]));
    $footer = array_values(array_filter([
        $billing ? ['Pricing', route('pricing')] : null,
        ['Terms', route('terms')],
        ['Privacy', route('privacy')],
        ['Source code', 'https://github.com/Lifnaio/lifna-pilot'],
        ['Cloud', 'https://cloud.lifna.io'],
    ]));

    // Demo data for the walkthroughs. Each step is something Pilot does today.
    $walkthroughs = [
        'code' => ['product' => 'Pilot', 'brand' => 'github', 'context' => 'issue #231 · GitHub', 'title' => 'Rate-limit the CSV export endpoint', 'steps' => [
            ['label' => 'Issue', 'tab' => 'Pick up the issue', 'badge' => 'Picked up', 'tone' => 'progress', 'lead' => 'Pilot picks up the GitHub issue and reads the parts of the TypeScript service it touches.', 'rows' => [['ok', 'source', 'acme/orders-api · issue #231'], ['ok', 'stack', 'TypeScript · Fastify · Vitest'], ['ok', 'notes', 'routes in src/routes; tests beside code']]],
            ['label' => 'Plan', 'tab' => 'Write a plan', 'badge' => 'Waiting for approval', 'tone' => 'progress', 'lead' => 'A plan in plain English, before any code is written.', 'rows' => [['progress', 'change', 'Limit /export to 5 requests a minute per key'], ['progress', 'change', 'Return 429 with a Retry-After header'], ['progress', 'test', 'Sixth request in a minute gets 429']]],
            ['label' => 'Approve', 'tab' => 'A person approves', 'badge' => 'Plan approved', 'tone' => 'ok', 'lead' => 'Priya approves the plan. A material change later would need approval again.', 'rows' => [['ok', 'Priya N', 'Approved for revision 2'], ['waiting', 'policy', 'merging stays with your team']]],
            ['label' => 'Draft PR', 'tab' => 'Draft pull request', 'badge' => 'Draft PR #418', 'tone' => 'progress', 'lead' => 'Pilot opens a draft pull request. Your CI runs and one check fails.', 'rows' => [['ok', 'branch', 'pilot/231-rate-limit-export'], ['ok', 'diff', '4 files, +121 −6'], ['bad', 'vitest', '1 test failed', 'Failed']]],
            ['label' => 'Checks', 'tab' => 'Fix the failing check', 'badge' => 'Checks passing', 'tone' => 'ok', 'lead' => 'The failure comes back into the task and Pilot pushes a fix. Your team reviews and merges.', 'rows' => [['ok', 'vitest', 'passed', 'Passed'], ['ok', 'eslint', 'passed', 'Passed'], ['waiting', 'review', 'waiting for your team', 'Waiting']]],
        ]],
        'drupal' => ['product' => 'Pilot', 'brand' => 'jira', 'context' => 'ACME-142 · Jira', 'title' => 'Let editors hide the cookie banner per page', 'steps' => [
            ['label' => 'Ticket', 'tab' => 'Pick up the ticket', 'badge' => 'Picked up', 'tone' => 'progress', 'lead' => 'Pilot picks up the Jira ticket with its attachment and reads the code it touches.', 'rows' => [['ok', 'source', 'ACME-142 · banner-spec.pdf'], ['ok', 'repo', 'acme/website · main'], ['ok', 'notes', 'config in config/sync; tests per module']]],
            ['label' => 'Plan', 'tab' => 'Write a plan', 'badge' => 'Waiting for approval', 'tone' => 'progress', 'lead' => 'A plan in plain English, before any code is written.', 'rows' => [['progress', 'change', 'Add a "Hide cookie banner" field'], ['progress', 'change', 'Skip the banner when it is ticked'], ['progress', 'test', 'Banner gone on /about, still on /']]],
            ['label' => 'Approve', 'tab' => 'A person approves', 'badge' => 'Plan approved', 'tone' => 'ok', 'lead' => 'Sam approves with a note. Pilot updates the plan and carries on.', 'rows' => [['ok', 'Sam K', 'Approved. Keep it off the home page too.'], ['ok', 'Pilot', 'Front page always shows the banner.']]],
            ['label' => 'Draft PR', 'tab' => 'Draft pull request', 'badge' => 'Draft PR #87', 'tone' => 'progress', 'lead' => 'Pilot opens a draft pull request on its own branch. One check fails.', 'rows' => [['ok', 'branch', 'pilot/acme-142-hide-cookie-banner'], ['ok', 'diff', '3 files, +84 −2'], ['bad', 'phpunit', '1 test failed', 'Failed']]],
            ['label' => 'Checks', 'tab' => 'Fix the failing check', 'badge' => 'Checks passing', 'tone' => 'ok', 'lead' => 'The failure comes back into the task and Pilot fixes it as a new commit. Your team reviews and merges.', 'rows' => [['ok', 'phpunit', 'passed', 'Passed'], ['ok', 'phpcs', 'passed', 'Passed'], ['waiting', 'review', 'waiting for your team', 'Waiting']]],
        ]],
    ];

    $flow = [
        ['Bring a request', 'Type it in, or import a GitHub, GitLab or Jira ticket.', 'You', false],
        ['Pilot reads the code', 'It gathers the files and notes the change needs.', 'Pilot', true],
        ['Approve the plan', 'Approval belongs to that revision. A material change asks again.', 'You', false],
        ['Draft pull request', 'On its own branch, on GitHub or as a GitLab draft merge request.', 'Pilot', true],
        ['CI until green, then review', 'Pilot fixes failing checks and answers reviews. Your team merges.', 'Pilot, then you', false],
    ];

    $features = [
        ['title' => 'Plans approved by a person', 'text' => 'Nothing is written until someone approves the plan.', 'status' => 'available'],
        ['title' => 'GitHub and GitLab', 'brands' => ['github', 'gitlab'], 'text' => 'Draft pull requests on GitHub, draft merge requests on GitLab.', 'status' => 'available'],
        ['title' => 'Issues and tickets as tasks', 'brands' => ['github', 'gitlab', 'jira'], 'text' => 'Import GitHub or GitLab issues and Jira tickets, with attachments, or turn a task written in Pilot into one. Pilot can plan tickets overnight.', 'status' => 'available'],
        ['title' => 'Follows through on the pull request', 'text' => 'Fixes failing checks from their output, answers review comments and, when you ask, resolves merge conflicts on GitHub.', 'status' => 'available'],
        ['title' => 'Team roles and audit trail', 'text' => 'Organisations, roles and an append-only log of every decision.', 'status' => 'available'],
        ['title' => 'AI spend you can see', 'text' => 'Every task shows what it cost. Your team uses its own Anthropic key, with no mark-up from Pilot.', 'status' => 'available'],
        ['title' => 'Active repositories', 'text' => 'Connect your Git organisations and choose which repositories are active. No projects to set up.', 'status' => 'available'],
        ['title' => 'Tasks across several repositories', 'text' => 'One task covers up to five repositories: one plan and one approval, then a pull request in each repository that needs a change, in merge order.', 'status' => 'available'],
        ['title' => 'Workflow library and builder', 'text' => 'Start from a template, set approvals, UAT timing and CI retry limits, and publish versions.', 'status' => 'available'],
        ['title' => 'Ticket updates as suggestions', 'text' => 'Pilot suggests Jira status changes; you accept, change or decline them. A workflow can make them automatic.', 'status' => 'available'],
        ['title' => 'Security update workflow', 'text' => 'An optional daily scan of GitHub Dependabot alerts starts one task per advisory and package. Merging stays with people.', 'status' => 'available'],
        ['title' => 'Testing in Pilot', 'text' => 'Hand a task to a teammate to test, before or after merge. They record a pass or a fail against the latest commits; a fail goes back to Pilot.', 'status' => 'available'],
        ['title' => 'Self-hosting', 'text' => 'Run Pilot on your own servers with no usage limits. Ready for evaluation from source; the production install guide is in development.', 'status' => 'development'],
        ['title' => 'Isolated test runs', 'text' => 'Run your tests in a sandbox before the pull request.', 'status' => 'planned'],
        ['title' => 'More AI providers and local models', 'text' => 'Today Pilot uses Anthropic models with your own key.', 'status' => 'planned'],
    ];

    $teams = [
        ['title' => 'Product teams', 'text' => 'Turn the backlog into reviewed pull requests in any language your repositories use.'],
        ['title' => 'Agencies', 'text' => 'Client tickets from Jira, with approvals and a record of who decided what. Reviewers and viewers are free.'],
        ['title' => 'Drupal developers', 'brands' => ['drupal'], 'text' => 'Knows config sync, modules and Drush conventions. Pairs with Lifna Cloud.', 'link' => ['Lifna Cloud', 'https://cloud.lifna.io', 'cloud']],
        ['title' => 'Open-source maintainers', 'text' => 'Read every line of Pilot, run it yourself, and contribute back.', 'link' => ['Pilot on GitHub', 'https://github.com/Lifnaio/lifna-pilot', 'github']],
    ];

    $hosting = [
        ['cells' => ['Managed by Lifna', 'We run Pilot. Sign up and connect GitHub or GitLab; bring your own AI provider key.', $billing ? 'Starter free' : '—'], 'status' => 'available'],
        ['cells' => ['Self-hosted by you', 'The same Apache-2.0 code on your infrastructure, with no usage limits. Evaluation from source today; production install guide in development', 'free'], 'status' => 'development'],
        ['cells' => ['On your laptop', 'DDEV setup for trying and contributing', 'free'], 'status' => 'available'],
    ];

    $faq = [
        ['Which languages and frameworks does Pilot work with?', 'Pilot works from your repository and your CI, so it is not tied to one stack. Drupal is one audience among several.'],
        ['Will Pilot merge or deploy anything on its own?', 'No. It opens draft pull requests. Merging and deploying stay with your team.'],
        ['Which AI models does it use?', 'Anthropic models, with your organisation’s own API key. More providers and local models are planned.'],
        ['Does Pilot run my tests?', 'It reads the results from your CI and fixes failing checks. People test in Pilot by recording a pass or fail against the latest commits. Running tests in an isolated sandbox is planned.'],
        ['Can I run it myself?', 'Yes. Self-hosting is part of Pilot, not a paid extra, and has no usage limits. The code is Apache-2.0 on GitHub; you can run it from source today to evaluate it, and the production install guide, signed releases and updates are in development.'],
    ];
@endphp
<x-marketing.layout
    :assets="['resources/css/app.css', 'resources/js/app.js']"
    product="Pilot"
    title="Lifna Pilot: from ticket to reviewed pull request"
    description="Open-source AI development for any language. Pilot plans from a ticket, a person approves, and it opens a draft pull request. It never merges on its own."
    :nav="$nav"
    :sign-in="route('login')"
    :legal="\App\Services\Legal\CompanyDetails::line()"
    :cta="$canRegister ? [$startLabel, route('register')] : null"
    :footer-links="$footer"
    :schema="['@type' => 'SoftwareApplication', 'name' => 'Lifna Pilot', 'applicationCategory' => 'DeveloperApplication', 'operatingSystem' => 'Web', 'license' => 'https://www.apache.org/licenses/LICENSE-2.0', 'codeRepository' => 'https://github.com/Lifnaio/lifna-pilot', 'url' => route('home'), 'description' => 'Open-source AI-assisted development: from a ticket to a reviewed draft pull request, with people approving each step.', 'offers' => ['@type' => 'Offer', 'price' => 0, 'priceCurrency' => 'GBP']]"
>
    <x-slot:head>
        <meta property="og:locale" content="en_GB">
        <meta name="twitter:card" content="summary">
    </x-slot:head>

    <x-marketing.hero
        eyebrow="Open source · Apache-2.0 · Any language"
        title="From ticket to reviewed pull request, with your team deciding each step."
        lead="Pilot reads a ticket and the code it touches, writes a plan for a person to approve, then opens a draft pull request and works through your CI until it passes. It never merges on its own."
        :note="$billing ? 'Starter is free for '.$starter['active_repositories'].' active repositories, '.$starter['paid_seats'].' people and '.$starter['tasks_per_month'].' tasks a month. No card needed.' : 'Open source under the Apache-2.0 licence.'"
    >
        <x-slot:actions>
            <x-lifna::button size="lg" :href="$startUrl">{{ $startLabel }}</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" href="https://github.com/Lifnaio/lifna-pilot">Read the code on GitHub</x-lifna::button>
        </x-slot:actions>
        <div class="mt-14" data-walkthrough-tabs>
            <div role="tablist" aria-label="Choose a walkthrough" class="mb-3 flex flex-wrap gap-2">
                @foreach (['code' => ['TypeScript API · GitHub issue', 'github'], 'drupal' => ['Drupal site · Jira ticket', 'jira']] as $key => [$label, $brand])
                    <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? 0 : -1 }}" class="rounded-control border border-line-control px-3 py-1.5 text-[13px] font-medium [@media(pointer:coarse)]:min-h-11 inline-flex items-center gap-1.5 aria-selected:border-fg aria-selected:bg-fg aria-selected:text-fg-inverse"><x-lifna::brand-logo :brand="$brand" size="xs" :mono="true" />{{ $label }}</button>
                @endforeach
            </div>
            @foreach ($walkthroughs as $key => $w)
                <div role="tabpanel" id="panel-{{ $key }}" aria-labelledby="tab-{{ $key }}" @if (! $loop->first) hidden @endif><x-marketing.walkthrough :w="$w" /></div>
            @endforeach
        </div>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="how-it-works" title="How a task moves">
        <ol class="mt-8 grid gap-6 sm:grid-cols-2 lg:grid-cols-5">
            @foreach ($flow as $i => [$title, $text, $who, $byPilot])
                <li @class(['border-t-2 pt-4', 'border-accent' => $byPilot, 'border-line-strong' => ! $byPilot])>
                    <span class="font-mono text-xs text-fg-subtle">{{ $i + 1 }}</span>
                    <h3 class="mt-1 text-[15px] font-semibold">{{ $title }}</h3>
                    <p class="mt-1.5 text-sm text-fg-muted">{{ $text }}</p>
                    <p class="mt-2 text-xs text-fg-subtle">{{ $who }}</p>
                </li>
            @endforeach
        </ol>
    </x-marketing.section>

    <x-marketing.section :n="2" id="features" title="What works today, and what is next" intro="Every feature carries its status. Nothing marked planned is sold as ready." alt>
        <x-marketing.features :items="$features" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="teams" title="Built for the way your team already works">
        <x-marketing.features :items="$teams" :columns="4" />
    </x-marketing.section>

    <x-marketing.section :n="4" id="self-host" title="Managed by Lifna, or self-hosted by you" intro="Managed means Lifna runs Pilot for you. Self-hosted means you install the same open-source software on your own servers, with no Lifna account and no usage limits." alt>
        <x-marketing.table :cols="['Option', 'What you get', 'Price', 'Status']" :rows="$hosting" :mono="[2]" />
        <p class="mt-6 text-sm"><a href="https://lifna.io/managed-or-self-hosted/" class="underline decoration-line-strong underline-offset-4 hover:decoration-fg">Compare managed and self-hosted Lifna</a></p>
    </x-marketing.section>

    @if ($billing)
        <x-marketing.section :n="5" id="plans" title="Plans and prices" intro="Managed by Lifna, with your own AI provider key and no mark-up on AI. Prices are in pounds, plus VAT where it applies.">
            @include('partials.plans')
            <p class="mt-8 text-sm"><a href="{{ route('pricing') }}" class="underline decoration-line-strong underline-offset-4 hover:decoration-fg">Pricing questions answered</a></p>
        </x-marketing.section>
    @endif

    <x-marketing.faq :items="$faq" :alt="$billing" />
</x-marketing.layout>
