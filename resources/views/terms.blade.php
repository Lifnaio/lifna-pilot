@php
    $operator = config('pilot.privacy.operator') ?: 'the organisation that runs this Pilot installation';
    $legalName = config('pilot.privacy.legal_name');
    $companyNumber = config('pilot.privacy.company_number');
    $office = config('pilot.privacy.registered_office');
    $contact = config('pilot.privacy.terms_email') ?: config('pilot.privacy.contact');
    $law = config('pilot.privacy.governing_law');
    // Plans, payments and cancellation only exist where the operator charges for Pilot.
    $billing = config('pilot.billing.enabled');
    $money = fn (int|float $pounds) => '£'.number_format($pounds, floor($pounds) == $pounds ? 0 : 2);
    $who = ($legalName ?: $operator)
        .($companyNumber ? ', a company registered under number '.$companyNumber : '')
        .($office ? ', with its registered office at '.$office : '');
    $h2 = 'text-base font-semibold text-fg';
    $link = 'font-medium text-accent-fg hover:text-fg';
@endphp

<x-layouts.guest title="Terms of service" wide>
    <x-lifna::card padding="p-6 sm:p-10">
        <article class="space-y-8 text-sm leading-6 text-fg-muted">
            <header>
                <h1 class="text-2xl font-semibold text-fg">Terms of service</h1>
                <p class="mt-1 text-fg-muted">Last updated {{ \Illuminate\Support\Carbon::parse(config('pilot.terms.version'))->format('j F Y') }}</p>
                <p class="mt-4">
                    These terms apply when you use this Pilot installation at {{ parse_url(config('app.url'), PHP_URL_HOST) ?: config('app.url') }}.
                    Pilot is a tool for businesses and professionals: it plans and writes changes to code, and people on your team approve each step and decide what is merged.
                    By creating an account or using Pilot, you accept these terms on behalf of yourself and the team you use it for.
                </p>
            </header>

            <section>
                <h2 class="{{ $h2 }}">Who we are</h2>
                <p class="mt-2">
                    This installation is run by {{ $who }}.
                    In these terms, "we" means them and "you" means you and your team.
                    @if ($contact)
                        Questions about these terms go to <a href="mailto:{{ $contact }}" class="{{ $link }}">{{ $contact }}</a>.
                    @endif
                </p>
                <p class="mt-2">
                    Pilot's source code is open source under the <a href="https://www.apache.org/licenses/LICENSE-2.0" class="{{ $link }}">Apache License 2.0</a>.
                    That licence covers the software. These terms cover the service we run with it. Running your own copy is not covered by these terms.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Your account and your team</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li>Keep your sign-in details safe and tell us if you think someone else has used your account.</li>
                    <li>Owners and admins decide who joins the team, which repositories Pilot may use and who may approve plans. They are responsible for what members do in the team.</li>
                    <li>You must have the right to connect each repository, ticket system and hosting account you link to Pilot.</li>
                </ul>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Your code and what Pilot writes</h2>
                <p class="mt-2">
                    Your code, tickets and the changes Pilot writes for you belong to you or whoever already owns them. We claim no ownership of them.
                    You give us permission to store and process them only as needed to run Pilot for you, as the <a href="{{ route('privacy') }}" class="{{ $link }}">privacy policy</a> describes.
                </p>
                <p class="mt-2">
                    Pilot uses AI models, which can be wrong. Pilot opens draft pull requests and never merges or deploys on its own.
                    Your team is responsible for reviewing, testing and approving every change before it is merged or deployed.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">AI providers and other services</h2>
                <p class="mt-2">
                    Pilot uses your team's own AI provider key. Your use of that provider, and what it charges, is between you and the provider, under its terms.
                    The same goes for GitHub, GitLab, Jira and any hosting or logging service you connect. We are not responsible for those services or for changes they make to how they work.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Acceptable use</h2>
                <p class="mt-2">Don't use Pilot to:</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li>break the law or anyone's rights, including by working on code you have no right to change;</li>
                    <li>write malware or anything meant to harm systems or people;</li>
                    <li>get around Pilot's limits, permissions or security, or reach other teams' data;</li>
                    <li>put an unreasonable load on the service, or resell it without our agreement.</li>
                </ul>
            </section>

            @if ($billing)
                <section>
                    <h2 class="{{ $h2 }}">Plans and payment</h2>
                    <ul class="mt-2 list-disc space-y-1 pl-5">
                        <li>Starter is free, within the limits shown on the <a href="{{ route('pricing') }}" class="{{ $link }}">pricing page</a>.</li>
                        <li>Team is charged per seat: {{ $money(config('pilot.billing.seat_price.monthly')) }} a seat a month, or {{ $money(config('pilot.billing.seat_price.yearly')) }} a seat a month paid yearly, plus VAT where it applies. Owners, admins and developers are seats; reviewers and viewers are free.</li>
                        @if (config('pilot.billing.trial_days') > 0)
                            <li>A team can try Team free for {{ config('pilot.billing.trial_days') }} days, once and without a card. We don't charge for a trial. When it ends, your team moves to Starter unless an owner has chosen a paid plan.</li>
                        @endif
                        <li>If your team joins on a go-live offer, it lasts for the number of months shown when you join. The full price above applies after that.</li>
                        <li>Payments are taken by Stripe. A plan renews automatically at the end of each month or year until it is cancelled.</li>
                        <li>When members are added, removed or change role, the number of seats changes and the difference is added to or taken off your next invoice.</li>
                        <li>We will give at least 30 days' notice before changing the price of a plan you are on. The change applies from your next renewal.</li>
                    </ul>
                </section>

                <section>
                    <h2 class="{{ $h2 }}">Cancelling</h2>
                    <p class="mt-2">
                        An owner can cancel at any time from the billing page. The plan stays active until the end of the period already paid for, and we don't refund the rest of that period unless the law requires it.
                        If a payment fails, the plan stays active while Stripe tries again. If it can't be collected, or the plan ends, your team moves back to Starter: nothing is deleted, but Starter's limits apply to new work.
                    </p>
                </section>
            @endif

            <section>
                <h2 class="{{ $h2 }}">Availability and changes</h2>
                <p class="mt-2">
                    We work to keep Pilot running and your data safe, but we don't promise it will always be available or free of errors.
                    We may change or remove features. If a change takes away something important that you pay for, we'll tell you in advance.
                    Features marked as in development or planned are not part of what you are buying.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Suspension and ending</h2>
                <p class="mt-2">
                    You can stop using Pilot and ask us to delete your account at any time.
                    We may suspend or close an account that breaks these terms, after warning you where that is reasonable.
                    When an account or team is closed, we delete its data as the privacy policy describes. Ask us first if you want a copy of your personal data.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Liability</h2>
                <p class="mt-2">
                    Nothing in these terms limits liability for death or personal injury caused by negligence, for fraud, or for anything else the law does not allow to be limited.
                    Otherwise, we are not liable for indirect or consequential loss, or for loss of profit, revenue, data or goodwill.
                    Our total liability in any 12 months is limited to what your team paid us for Pilot in those 12 months.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Changes to these terms</h2>
                <p class="mt-2">
                    If we change these terms, we'll update the date at the top. For a change that matters, we'll email owners at least 30 days before it applies. Carrying on with Pilot after that means you accept the new terms.
                </p>
            </section>

            <section>
                <h2 class="{{ $h2 }}">Law</h2>
                <p class="mt-2">
                    @if ($law)
                        These terms are governed by the law of {{ $law }}, and its courts deal with any dispute.
                    @else
                        These terms are governed by the law of the country where the operator of this installation is established, and its courts deal with any dispute.
                    @endif
                </p>
            </section>
        </article>
    </x-lifna::card>
</x-layouts.guest>
