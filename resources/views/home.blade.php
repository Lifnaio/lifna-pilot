@php
    $money = fn (int|float $pounds) => '£'.number_format($pounds, floor($pounds) == $pounds ? 0 : 2);
    $startUrl = $canRegister ? route('register') : route('login');
    $startLabel = $canRegister ? ($billing ? 'Start free' : 'Create an account') : 'Sign in';
    $features = [
        ['lucide:ticket', 'Pick up Jira and GitHub tickets', 'Pick up a ticket from the Tickets tab, or let Pilot pick up the ones that match your rules. Jira files and links come with it.'],
        ['lucide:git-branch', 'Link GitLab projects', 'Link projects on gitlab.com and git.drupalcode.org, and Pilot plans against their code. Merge requests aren\'t supported yet.'],
        ['lucide:clipboard-check', 'Plans you approve', 'Every change starts as a plan in plain English: what changes, which files, and how to test it. Your team chooses who may approve.'],
        ['lucide:git-pull-request', 'Draft pull requests', 'An approved plan becomes a draft pull request on a new branch. Pilot never merges or deploys on its own.'],
        ['lucide:message-circle-question', 'Question cards', 'When a ticket is unclear, Pilot asks instead of guessing. Answer with a click and the task carries on.'],
        ['lucide:refresh-cw', 'Pull request follow-up', 'Pilot answers review comments with a new plan for you to approve, and fixes failing checks and simple merge conflicts as new commits.'],
        ['lucide:chart-column', 'AI spend you can see', 'See what every task cost, by project and by person. Your team uses its own Anthropic key, with no mark-up from Pilot.'],
        ['lucide:shield-check', 'Open source, no tracking', 'Apache-2.0 licensed, so you can run your own copy. No analytics, no ads and no tracking.'],
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lifna Pilot · Tickets to pull requests, with people in control</title>
    <meta name="description" content="Pilot picks up Jira and GitHub tickets, writes a plan for you to approve and opens a draft pull request. Nothing merges without a person saying so.">
    <x-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-canvas font-sans text-slate-900 antialiased">
    <header class="sticky top-0 z-30 border-b border-slate-200/70 bg-white/80 backdrop-blur">
        <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-4 px-4 sm:px-6">
            <a href="{{ route('home') }}" aria-label="Lifna Pilot home"><x-logo /></a>
            <nav class="hidden items-center gap-6 text-sm font-medium text-slate-600 md:flex" aria-label="Sections">
                <a href="#how-it-works" class="hover:text-purple-700">How it works</a>
                <a href="#features" class="hover:text-purple-700">Features</a>
                @if ($billing)
                    <a href="#pricing" class="hover:text-purple-700">Pricing</a>
                @endif
            </nav>
            <div class="flex items-center gap-2">
                <x-lifna::button variant="ghost" :href="route('login')">Sign in</x-lifna::button>
                @if ($canRegister)
                    <x-lifna::button :href="route('register')" class="hidden sm:inline-flex">{{ $startLabel }}</x-lifna::button>
                @endif
            </div>
        </div>
    </header>

    <main>
        {{-- Hero --}}
        <section class="relative overflow-hidden">
            <div class="pointer-events-none absolute inset-x-0 -top-40 h-96 bg-gradient-to-b from-purple-100/70 to-transparent" aria-hidden="true"></div>
            <div class="relative mx-auto grid max-w-6xl items-center gap-12 px-4 py-16 sm:px-6 lg:grid-cols-2 lg:py-24">
                <div>
                    <x-lifna::badge tone="purple" icon="lucide:user-check">People decide, Pilot does the work</x-lifna::badge>
                    <h1 class="mt-5 text-4xl font-semibold tracking-tight text-slate-900 sm:text-5xl">
                        Turn tickets into pull requests, <span class="text-purple-700">with you approving every step</span>
                    </h1>
                    <p class="mt-5 max-w-xl text-lg leading-8 text-slate-600">
                        Pilot picks up a Jira or GitHub ticket, reads your code and writes a plan. Once someone on your team approves it, Pilot opens a draft pull request for you to review.
                    </p>
                    <div class="mt-8 flex flex-wrap items-center gap-3">
                        <x-lifna::button size="lg" :href="$startUrl" icon-right="lucide:arrow-right">{{ $startLabel }}</x-lifna::button>
                        <x-lifna::button size="lg" variant="secondary" href="#how-it-works">See how it works</x-lifna::button>
                    </div>
                    <p class="mt-4 text-sm text-slate-500">
                        @if ($billing)
                            Free for {{ $starter['projects'] }} project and up to {{ $starter['paid_seats'] }} people. No card needed.
                        @else
                            Open source under the Apache-2.0 licence.
                        @endif
                    </p>
                </div>

                {{-- A static picture of a task, drawn in HTML so it stays sharp and needs no image. --}}
                <div aria-hidden="true" class="relative">
                    <div class="absolute -inset-4 rounded-3xl bg-gradient-to-br from-purple-200/60 via-white to-cyan-100/60 blur-2xl"></div>
                    <x-lifna::card class="relative" padding="p-0">
                        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                            <div>
                                <p class="text-xs font-medium text-slate-500">ACME-142 · Jira</p>
                                <p class="mt-0.5 text-sm font-semibold text-slate-900">Let editors hide the cookie banner per page</p>
                            </div>
                            <x-lifna::badge tone="success" icon="lucide:check">Plan approved</x-lifna::badge>
                        </div>
                        <div class="space-y-4 px-5 py-5 text-sm">
                            <div class="rounded-lg bg-slate-50 px-4 py-3">
                                <p class="font-medium text-slate-900">Plan</p>
                                <ol class="mt-2 space-y-1.5 text-slate-600">
                                    <li class="flex gap-2"><iconify-icon icon="lucide:file-code" class="mt-0.5 text-purple-700"></iconify-icon>Add a "Hide cookie banner" field to basic pages</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:file-code" class="mt-0.5 text-purple-700"></iconify-icon>Skip the banner when the field is ticked</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:list-checks" class="mt-0.5 text-purple-700"></iconify-icon>Test steps for UAT</li>
                                </ol>
                            </div>
                            <div class="flex items-start gap-3">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-semibold text-purple-800">SK</span>
                                <p class="rounded-lg bg-purple-50 px-3 py-2 text-slate-700">Approved. Keep it off the home page too, please.</p>
                            </div>
                            <div class="flex items-center justify-between rounded-lg border border-slate-200 px-4 py-3">
                                <span class="flex items-center gap-2 font-medium text-slate-900"><iconify-icon icon="lucide:git-pull-request" class="text-emerald-600"></iconify-icon>Draft pull request #87</span>
                                <span class="text-xs text-slate-500">Waiting for your review</span>
                            </div>
                        </div>
                    </x-lifna::card>
                </div>
            </div>
        </section>

        {{-- How it works --}}
        <section id="how-it-works" class="scroll-mt-20 border-y border-slate-200 bg-white">
            <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
                <h2 class="text-3xl font-semibold tracking-tight text-slate-900">How it works</h2>
                <p class="mt-3 max-w-2xl text-slate-600">Three steps, and a person signs off on each one that matters.</p>
                <ol class="mt-10 grid gap-6 md:grid-cols-3">
                    @foreach ([
                        ['lucide:inbox', 'Pick up a ticket', 'Choose a ticket from Jira or GitHub, or write one in Pilot. Pilot gathers the ticket, its files and the code it touches.'],
                        ['lucide:clipboard-check', 'Approve the plan', 'Pilot explains what it will change and how to test it. Ask questions or request changes in the task chat, then approve.'],
                        ['lucide:git-pull-request', 'Review the pull request', 'Pilot opens a draft pull request and follows up on review comments. Your team merges when it\'s ready.'],
                    ] as $step => [$icon, $title, $text])
                        <li class="relative rounded-xl border border-slate-200 bg-canvas p-6">
                            <span class="text-xs font-semibold uppercase tracking-wide text-purple-700">Step {{ $step + 1 }}</span>
                            <span class="mt-3 flex"><iconify-icon icon="{{ $icon }}" class="text-2xl text-purple-700"></iconify-icon></span>
                            <h3 class="mt-3 text-lg font-semibold text-slate-900">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $text }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        {{-- Features --}}
        <section id="features" class="scroll-mt-20">
            <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
                <h2 class="text-3xl font-semibold tracking-tight text-slate-900">Built for agencies and the clients they work with</h2>
                <p class="mt-3 max-w-2xl text-slate-600">Pilot fits around the tools you already use, and it never does anything your team hasn't agreed to.</p>
                <div class="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($features as [$icon, $title, $text])
                        <x-lifna::card class="h-full">
                            <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-purple-100 text-purple-700">
                                <iconify-icon icon="{{ $icon }}" class="text-xl"></iconify-icon>
                            </span>
                            <h3 class="mt-4 text-base font-semibold text-slate-900">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $text }}</p>
                        </x-lifna::card>
                    @endforeach
                </div>
            </div>
        </section>

        @if ($billing)
            {{-- Pricing --}}
            <section id="pricing" class="scroll-mt-20 border-y border-slate-200 bg-white">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
                    <h2 class="text-3xl font-semibold tracking-tight text-slate-900">Simple pricing</h2>
                    <p class="mt-3 max-w-2xl text-slate-600">Pay for the people who do the work. Clients who only review and sign off are free.</p>
                    <div class="mt-10 grid gap-6 lg:grid-cols-2">
                        <x-lifna::card padding="p-0">
                            <div class="flex h-full flex-col p-6" data-plan="starter">
                                <h3 class="text-lg font-semibold text-slate-900">Starter</h3>
                                <p class="mt-1 text-sm text-slate-500">For trying Pilot on one project.</p>
                                <p class="mt-5 text-4xl font-semibold text-slate-900">Free</p>
                                <ul class="mt-6 space-y-3 text-sm text-slate-700">
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>{{ $starter['projects'] }} project</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>Up to {{ $starter['paid_seats'] }} owners, admins or developers</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>{{ $starter['tasks_per_month'] }} new tasks a month</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>Every feature, including Jira and GitHub</li>
                                </ul>
                                <div class="mt-auto pt-8">
                                    <x-lifna::button variant="secondary" size="lg" class="w-full" :href="$startUrl">{{ $canRegister ? 'Start free' : 'Sign in' }}</x-lifna::button>
                                </div>
                            </div>
                        </x-lifna::card>
                        <x-lifna::card padding="p-0" tone="accent">
                            <div class="flex h-full flex-col p-6" data-plan="team">
                                <div class="flex items-center justify-between">
                                    <h3 class="text-lg font-semibold text-slate-900">Team</h3>
                                    <x-lifna::badge tone="purple">Save 20% yearly</x-lifna::badge>
                                </div>
                                <p class="mt-1 text-sm text-slate-500">For agencies and product teams.</p>
                                <p class="mt-5 text-4xl font-semibold text-slate-900">{{ $money($seatPrice['monthly']) }}<span class="text-base font-normal text-slate-500"> a seat a month</span></p>
                                <p class="mt-1 text-sm text-slate-600">or {{ $money($seatPrice['yearly']) }} a seat a month, paid yearly</p>
                                <ul class="mt-6 space-y-3 text-sm text-slate-700">
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>Unlimited projects and tasks</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>Owners, admins and developers are seats</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>Reviewers and viewers are free, so clients can approve plans at no cost</li>
                                    <li class="flex gap-2"><iconify-icon icon="lucide:check" class="mt-0.5 text-emerald-600"></iconify-icon>Seats follow your members, and Stripe adjusts the next invoice</li>
                                </ul>
                                <div class="mt-auto pt-8">
                                    <x-lifna::button size="lg" class="w-full" :href="$canRegister ? route('register', ['account' => 'team']) : route('login')">{{ $canRegister ? 'Start a team' : 'Sign in' }}</x-lifna::button>
                                </div>
                            </div>
                        </x-lifna::card>
                    </div>
                    <div class="mt-6 flex gap-3 rounded-xl bg-slate-50 px-5 py-4 text-sm text-slate-600">
                        <iconify-icon icon="lucide:bot" class="mt-0.5 shrink-0 text-lg text-purple-700"></iconify-icon>
                        <p><strong class="font-semibold text-slate-900">AI is billed by Anthropic, not by Pilot.</strong> Your team adds its own Anthropic key, so you pay Anthropic's prices directly and see each task's cost in Pilot. Prices are in pounds, plus VAT where it applies. Teams start on Starter and can upgrade at any time.</p>
                    </div>
                </div>
            </section>
        @endif

        {{-- Closing call to action --}}
        <section>
            <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
                <div class="rounded-2xl bg-purple-700 px-6 py-12 text-center text-white sm:px-12">
                    <h2 class="text-3xl font-semibold tracking-tight">Hand Pilot your next ticket</h2>
                    <p class="mx-auto mt-3 max-w-xl text-purple-100">Set up a project, connect GitHub and pick up a ticket. You'll see the plan before anything changes.</p>
                    <div class="mt-8 flex flex-wrap justify-center gap-3">
                        @if ($canRegister)
                            <a href="{{ route('register') }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-5 py-2.5 text-sm font-semibold text-purple-800 shadow-sm hover:bg-purple-50">Just me</a>
                            <a href="{{ route('register', ['account' => 'team']) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-purple-300 px-5 py-2.5 text-sm font-semibold text-white hover:bg-purple-600">Start a team</a>
                        @else
                            <a href="{{ route('login') }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-5 py-2.5 text-sm font-semibold text-purple-800 shadow-sm hover:bg-purple-50">Sign in</a>
                        @endif
                    </div>
                </div>
            </div>
        </section>
    </main>

    <footer class="border-t border-slate-200">
        <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-4 px-4 py-8 text-sm text-slate-500 sm:flex-row sm:px-6">
            <p>Lifna Pilot. Open-source AI development with humans in control.</p>
            <nav class="flex items-center gap-5" aria-label="Footer">
                <a href="{{ route('privacy') }}" class="hover:text-purple-700">Privacy</a>
                <a href="https://github.com/Lifnaio/lifna-pilot" class="hover:text-purple-700" rel="noopener">Source code</a>
                <a href="{{ route('login') }}" class="hover:text-purple-700">Sign in</a>
            </nav>
        </div>
    </footer>
</body>
</html>
