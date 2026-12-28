@php
    $operator = config('pilot.privacy.operator') ?: 'the organisation that runs this Pilot installation';
    $contact = config('pilot.privacy.contact');
    $hosting = config('pilot.privacy.hosting');
@endphp

<x-layouts.guest title="Privacy" wide>
    <x-lifna::card padding="p-6 sm:p-10">
        <article class="space-y-8 text-sm leading-6 text-fg-muted">
            <header>
                <h1 class="text-2xl font-semibold text-fg">Privacy policy</h1>
                <p class="mt-1 text-fg-muted">Last updated 14 December 2026</p>
                <p class="mt-4">
                    This policy explains what Lifna Pilot stores about you, why, and who else sees it.
                    Pilot plans, builds and tests changes to your code, and people approve every step.
                    We collect only what that needs. We don't sell data, show ads or run analytics or tracking.
                </p>
            </header>

            <section>
                <h2 class="text-base font-semibold text-fg">Who we are</h2>
                <p class="mt-2">
                    This installation of Pilot at {{ parse_url(config('app.url'), PHP_URL_HOST) ?: config('app.url') }} is run by {{ $operator }}, which is the data controller for the personal data described here.
                    @if ($contact)
                        You can reach us about privacy at <a href="mailto:{{ $contact }}" class="font-medium text-accent-fg hover:text-fg">{{ $contact }}</a>.
                    @endif
                </p>
                <p class="mt-2">
                    Pilot is open-source software. If your team runs its own copy, whoever runs that copy is responsible for it, and this policy does not cover it.
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">What we store</h2>
                <dl class="mt-3 space-y-4">
                    <div>
                        <dt class="font-medium text-fg">Your account</dt>
                        <dd class="mt-1">Your name, email address and a hashed password (we never store it in plain text). While you are signed in we keep a session with your IP address and browser details, and note when you last used Pilot, so we can keep you signed in and spot misuse. If this installation asks people to accept its terms, we record which version you accepted and when.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Devices with push notifications</dt>
                        <dd class="mt-1">When you turn push notifications on, we store the address your browser's push service gave us for that browser, the keys that encrypt messages to it, a name such as "Safari on iPhone" and when it was last used. The address and keys are encrypted. Turning notifications off or removing the device deletes them, and one that stops working is deleted after 30 days.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Your teams</dt>
                        <dd class="mt-1">Team names, who belongs to each team and their role, team settings, and invitations, including the email address an invitation was sent to.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Connected GitHub accounts</dt>
                        <dd class="mt-1">When a team installs the Pilot GitHub App, we store the installation ID and the GitHub account or organisation name, and which repositories are linked to Pilot. We don't store GitHub passwords or long-lived GitHub tokens: Pilot asks GitHub for a short-lived token each time it needs one.</dd>
                        <dd class="mt-1">When you link your own GitHub account under Your account, we store your GitHub username and account number. Pilot then shows your public GitHub photo to people who can see you in Pilot; their browser loads it straight from GitHub. Unlinking removes it.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Connected Atlassian accounts</dt>
                        <dd class="mt-1">When you link Jira, we store the Jira site your team connected (its ID, name and address) and the OAuth access and refresh tokens Atlassian issues for your account. The tokens are encrypted. Pilot asks for permission to read Jira work items and to add comments. It only adds a comment when a person in your team reviews it and chooses to post it, and the comment is posted as that person. We never see your Atlassian password.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Connected Figma accounts and designs</dt>
                        <dd class="mt-1">When you connect Figma, we store your Figma account's ID and name and the access tokens Figma issues, encrypted. Pilot can only read. For each design you add to a task we keep a picture of that frame, its sizes, colours and text, the file's name, and the name of whoever last edited the file. They are shown to people who can open the task and sent to your AI provider with it. We never see your Figma password.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">AI provider keys</dt>
                        <dd class="mt-1">The Anthropic API key your team adds, encrypted, plus its last few characters so you can tell keys apart.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Your work</dt>
                        <dd class="mt-1">Repositories and their settings, tasks, task chats, plans, and links to branches and pull requests. When you import a GitHub issue or Jira ticket, we store its key, title, description, type, status, priority and the name of its reporter. While working on a task, Pilot reads files from the linked repository. Pilot also keeps short notes about each linked repository, such as how it is laid out and lessons from merged tasks, with every earlier version. The notes are written by the AI provider, leave out names, email addresses and client details, and your team can edit or clear them.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Usage and spend</dt>
                        <dd class="mt-1">For each AI reply, the model used, token counts and an estimated cost, so your team can see and cap its AI spend.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Support messages</dt>
                        <dd class="mt-1">When you contact support from Pilot, we keep your message, its topic, the team you sent it from and the Pilot page you came from, and email it to our support inbox with your name and email address so we can reply. Support messages are never sent to an AI provider.</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-fg">Audit log</dt>
                        <dd class="mt-1">A record of security-relevant actions, such as who changed a role, connected an account or approved a plan, and when.</dd>
                    </div>
                </dl>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">How we use it</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li>To provide Pilot: sign you in, run your teams, plan and make the code changes you ask for, and open pull requests.</li>
                    <li>To send the emails Pilot needs, such as team invitations and password resets.</li>
                    <li>To answer you when you contact support.</li>
                    <li>To keep Pilot secure, investigate misuse and keep the audit log your team relies on.</li>
                </ul>
                <p class="mt-2">
                    Our legal basis is the contract with you or your team to provide the service, and our legitimate interest in keeping it secure.
                    We don't use your code, tickets or chats to train AI models.
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">Who else sees it</h2>
                <ul class="mt-2 list-disc space-y-2 pl-5">
                    <li><span class="font-medium text-fg">Anthropic</span>, the AI provider. To plan and write changes, Pilot sends Anthropic the task chat, the plan, relevant repository files and the text of imported issues or tickets, and, where a team turns on log search, error lines from its Logz.io account with email and IP addresses, tokens and other identifiers masked first. It uses your team's own API key, so your team's agreement with Anthropic applies. Pilot never sends passwords, API keys or access tokens to an AI provider.</li>
                    <li><span class="font-medium text-fg">GitHub and Atlassian</span>, when your team connects them, so Pilot can read repositories, issues and tickets and open pull requests on your behalf.</li>
                    <li><span class="font-medium text-fg">Resend</span>, which delivers our emails. It receives the recipient's email address and the message.</li>
                    <li><span class="font-medium text-fg">Your browser's push service</span> (Apple, Google, Microsoft or Mozilla), if you turn push notifications on. It passes each message to your device. Messages are encrypted so that only your browser can read them.</li>
                    @if ($hosting)
                        <li><span class="font-medium text-fg">Our hosting provider</span>, {{ $hosting }}, which runs the servers and database Pilot uses.</li>
                    @else
                        <li><span class="font-medium text-fg">Our hosting provider</span>, which runs the servers and database Pilot uses.</li>
                    @endif
                </ul>
                <p class="mt-2">
                    Some of these providers process data outside the UK and EEA, mainly in the United States. Where they do, transfers are covered by safeguards such as standard contractual clauses.
                    We share data with others only if the law requires it.
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">Cookies</h2>
                <p class="mt-2">
                    Pilot sets only the cookies it needs to work: a session cookie that keeps you signed in, a security token that protects forms, a "keep me signed in" cookie if you choose that option, and one that remembers which device this is if you turn push notifications on.
                    There are no analytics, advertising or third-party cookies.
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">How we protect it</h2>
                <p class="mt-2">
                    All traffic uses HTTPS. Passwords are hashed. API keys and OAuth tokens are encrypted in the database and never shown again after you save them.
                    Every team's data is kept separate from every other team's.
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">How long we keep it</h2>
                <p class="mt-2">
                    We keep your data while your account or team uses Pilot. Disconnecting Jira or Figma deletes the stored tokens straight away, saved Figma designs are deleted when their task finishes, and you can remove the GitHub App from GitHub at any time.
                    Sessions expire after a period of inactivity. If you ask us to delete your account, we delete your personal data within 30 days, except where we must keep something by law.
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">Your rights</h2>
                <p class="mt-2">
                    Under the UK GDPR and EU GDPR you can ask to see, correct, export or delete your personal data, and object to or restrict how we use it.
                    @if ($contact)
                        Email <a href="mailto:{{ $contact }}" class="font-medium text-accent-fg hover:text-fg">{{ $contact }}</a> and we will reply within a month.
                    @else
                        Contact the operator of this installation and they will reply within a month.
                    @endif
                    If you are unhappy with how we handle your data, you can complain to your data protection authority. In the UK that is the Information Commissioner's Office (ico.org.uk).
                </p>
            </section>

            <section>
                <h2 class="text-base font-semibold text-fg">Changes</h2>
                <p class="mt-2">If we change this policy, we will update the date at the top and, for significant changes, tell you by email or in Pilot.</p>
            </section>
        </article>
    </x-lifna::card>
</x-layouts.guest>
