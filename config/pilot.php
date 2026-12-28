<?php

use App\Services\Hosting\Lifna\LifnaProvider;
use App\Services\Hosting\Upsun\UpsunProvider;
use App\Services\Hosting\Vallic\VallicProvider;
use App\Services\Logs\Logzio\LogzioProvider;

return [

    // Lets people whose Pilot account is already linked to GitHub sign in through GitHub. Needs the GitHub App (docs/github-app.md).
    'github_sign_in' => (bool) env('PILOT_GITHUB_SIGN_IN', false),

    // New accounts confirm their email before they can connect GitHub, Jira, GitLab, an AI key, hosting or logs.
    // Turn off only on an install that can't send email; people created with pilot:create-user are verified anyway.
    'email_verification' => (bool) env('PILOT_EMAIL_VERIFICATION', true),

    // The What's new page (docs/feature-votes.md). Pilot reads this repository's releases, and its open issues with
    // the label are the features people vote on. Off, and GitHub is not asked, until a repository is named.
    'feedback' => [
        'repository' => env('PILOT_FEEDBACK_REPOSITORY'),
        'label' => env('PILOT_FEEDBACK_LABEL', 'open for votes'),
    ],

    'ai' => [
        // Models a team can pick for the task chat. The first is the default. Opus 5.6 and Fable 5.2 only work where
        // Anthropic keeps the account's data for 30 days, so Opus 5.5 stays for teams whose account keeps none.
        'chat_models' => [
            'claude-opus-5-6' => 'Claude Opus 5.6 (better results)',
            'claude-sonnet-5-6' => 'Claude Sonnet 5.6 (about half the cost of Opus)',
            'claude-fable-5-2' => 'Claude Fable 5.2 (most capable, about twice the cost of Opus)',
            'claude-opus-5-5' => 'Claude Opus 5.5 (for Anthropic accounts that keep no data)',
        ],

        // Thinking effort for the agent's replies, repository lookups and builds. Always sent, because the models'
        // own defaults differ: Fable 5.2 defaults to high, which spends more thinking tokens and lookups.
        'agent_effort' => env('PILOT_AGENT_EFFORT', 'medium'),

        // Small jobs such as naming a task use the cheapest model.
        'small_model' => 'claude-haiku-5-5',
        // Writes and updates each repository's notes (A34). Set it empty to turn repository notes off.
        'notes_model' => env('PILOT_NOTES_MODEL', 'claude-haiku-5-5'),

        // Helpers the agent sends to explore the repository in parallel, each returning a short summary.
        // Leave empty to turn helpers off; the agent then does all its own lookups.
        'helper_model' => env('PILOT_HELPER_MODEL', 'claude-haiku-5-5'),

        // Caps what one reply and one task can spend, so a long chat can't run up a surprise bill.
        'max_reply_tokens' => (int) env('PILOT_MAX_REPLY_TOKENS', 8000),
        'max_edit_tokens' => (int) env('PILOT_MAX_EDIT_TOKENS', 16000),
        // A large change is written one file per reply, streamed; this caps each of those replies.
        'max_file_tokens' => (int) env('PILOT_MAX_FILE_TOKENS', 64000),
        // The default for teams that haven't set their own under AI providers; 0 means no limit.
        'task_token_limit' => (int) env('PILOT_TASK_TOKEN_LIMIT', 2000000),

        // AI costs are shown in this currency, converted from Anthropic's US dollar prices at a fixed
        // rate the operator sets, so Pilot never fetches exchange rates. The rate is what one US dollar buys.
        'currency' => strtolower((string) env('PILOT_AI_CURRENCY', 'usd')),
        'usd_rate' => (float) env('PILOT_AI_USD_RATE', 1),

        // US dollars per million tokens, used only for Pilot's own spend estimates.
        // Prices change: check https://platform.claude.com/docs/en/about-claude/pricing and edit here.
        'prices' => [
            'claude-fable-5-2' => ['input' => 8.00, 'output' => 40.00, 'cache_read' => 0.20, 'cache_write' => 10.00, 'cache_write_1h' => 16.00],
            'claude-opus-5-6' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00, 'cache_write_1h' => 8.00],
            'claude-sonnet-5-6' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'cache_write_1h' => 4.00],
            'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00, 'cache_write_1h' => 8.00],
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50, 'cache_write_1h' => 4.00],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125, 'cache_write_1h' => 0.20],
            // Not offered, but Anthropic may answer with one of these when the chosen model declines a request.
            'claude-fable-5-1' => ['input' => 10.00, 'output' => 50.00, 'cache_read' => 0.25, 'cache_write' => 12.50, 'cache_write_1h' => 20.00],
            'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_read' => 0.50, 'cache_write' => 6.25, 'cache_write_1h' => 10.00],
            'claude-opus-4-8' => ['input' => 5.00, 'output' => 25.00, 'cache_read' => 0.50, 'cache_write' => 6.25, 'cache_write_1h' => 10.00],
            'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.20, 'cache_write' => 2.50, 'cache_write_1h' => 4.00],
        ],
    ],

    'security' => [
        // Caps how many remediation tasks a scheduled scan starts for one repository, worst first, so a backlog of alerts can't start dozens of AI replies at once.
        'tasks_per_scan' => 3,
    ],

    'jira' => [
        // A ticket with this label in a Pilot project's Jira project becomes a task automatically, where the project allows it.
        'pickup_label' => env('PILOT_JIRA_LABEL', 'lifna-pilot'),
        // Caps how many tickets one project picks up per run, so a bulk relabel can't start dozens of AI replies at once.
        'pickup_per_run' => 10,
        // The nightly plan-ahead run (pilot:plan-ahead). Each linked Jira project sets its own cap on tickets a night.
        'plan_ahead' => [
            'at' => '01:00',
            'timezone' => 'Europe/London',
            // Added to tickets Claude says need design before they can be planned.
            'design_label' => 'needs-design',
            // Search pages of 50 to look through for tickets not planned yet, so a long backlog can't keep the run busy.
            'max_pages' => 5,
        ],
    ],

    'gitlab' => [
        // GitLab sites people may connect with their own personal access token. Pilot calls only these hosts,
        // over HTTPS, and never follows redirects. Self-managed instances are not supported yet (docs/gitlab.md).
        'hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('PILOT_GITLAB_HOSTS', 'git.drupalcode.org,gitlab.com'))))),
    ],

    // Push notifications (docs/notifications.md). Off until a key pair is set: `php artisan pilot:push-keys` makes one.
    'push' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        // Where a push service can reach the operator about a problem: an https:// or mailto: address.
        'subject' => env('VAPID_SUBJECT') ?: env('APP_URL', 'http://localhost'),
        // The push services browsers use. Pilot sends to no other address, whatever a browser says.
        'services' => ['fcm.googleapis.com', '*.push.apple.com', '*.notify.windows.com', '*.push.services.mozilla.com'],
        // A demonstration environment reaches nothing outside itself (A56) unless this lets it reach the services above,
        // so notifications can be tried on real devices before a release.
        'in_demo' => (bool) env('PILOT_DEMO_PUSH', false),
    ],

    'hosting' => [
        // Hosting platforms teams can connect, read-only. Each implements App\Services\Hosting\HostingProvider.
        'providers' => [
            UpsunProvider::class,
            VallicProvider::class,
            LifnaProvider::class,
        ],

        // Prefills the Lifna address on the Hosting settings page. Teams can enter any Lifna installation.
        'lifna_url' => env('PILOT_LIFNA_URL'),
    ],

    'logs' => [
        // Log search services teams can connect, read-only. Each implements App\Services\Logs\LogProvider.
        'providers' => [
            LogzioProvider::class,
        ],
    ],

    // Paid plans for Lifna-managed Pilot (docs/billing.md). Off unless the operator turns it on, so a
    // self-hosted install never needs Stripe or a Lifna account and has no plan limits.
    'billing' => [
        'enabled' => (bool) env('PILOT_BILLING', false),
        'prices' => [
            'monthly' => env('PILOT_STRIPE_PRICE_MONTHLY'),
            'yearly' => env('PILOT_STRIPE_PRICE_YEARLY'),
        ],
        // Pounds a seat a month. Shown on every page with prices; Stripe's prices are what is charged, so change both.
        'seat_price' => ['monthly' => 20, 'yearly' => 16],
        // Go-live offer for a team's first Team plan (decision A83). Pilot makes the Stripe coupon itself.
        // Set the percent to 0 to stop offering it; teams already on it keep it.
        'launch_offer' => [
            'percent' => (int) env('PILOT_LAUNCH_DISCOUNT', 25),
            'months' => 12,
            'ends_on' => env('PILOT_LAUNCH_DISCOUNT_ENDS', '2027-03-31'),
        ],
        // Days of the Team plan a team can try once, with no card (decision A87). 0 stops offering it; trials
        // already running carry on to their end date.
        'trial_days' => (int) env('PILOT_TRIAL_DAYS', 14),
        // What a team gets on Starter, the free plan. Reviewers and viewers never count as people here.
        // An active repository is one connected to the team in Pilot (listed under Repositories). Removing it from
        // Pilot frees its place; its finished tasks stay. Workflow building and security updates are on every plan.
        'starter' => [
            'active_repositories' => 3,
            'paid_seats' => 3,
            'tasks_per_month' => 25,
        ],
    ],

    // Screenshots people attach in the task chat. Kept on a private disk and only ever served to members of the
    // task's team. On Laravel Cloud the local disk is wiped on deploy, so point this at an object storage bucket.
    'chat_images' => [
        'disk' => env('PILOT_CHAT_IMAGES_DISK', 'local'),
        // Anthropic refuses larger images, so this is also the most that can reach the agent.
        'max_bytes' => 5 * 1024 * 1024,
        'per_message' => 4,
        // Longest side Pilot accepts. Anthropic rejects images over 8000 pixels, and decoding a huge image could exhaust memory.
        'max_side' => 8000,
    ],

    // Text files people attach in the task chat, such as a log or a stack trace. Kept on the screenshot disk.
    'chat_files' => [
        'max_bytes' => 200 * 1024,
        'per_message' => 3,
        'extensions' => ['txt', 'log', 'md', 'csv', 'json', 'yaml', 'yml', 'xml', 'diff', 'patch', 'sql', 'html', 'css', 'js', 'ts', 'php', 'py'],
    ],

    // Lets Pilot regenerate composer.lock with Composer when a change needs it (decision A40). Composer only
    // resolves versions (no installs, scripts or plugins) and only fetches from these registries, so it is
    // off unless the operator turns it on: it is the one place Pilot reaches package registries itself.
    'composer' => [
        'enabled' => (bool) env('PILOT_COMPOSER_LOCKS', false),
        'registries' => array_values(array_filter(array_map('trim', explode(',', (string) env('PILOT_COMPOSER_REGISTRIES', 'packagist.org,packages.drupal.org,asset-packagist.org'))))),
        'timeout' => (int) env('PILOT_COMPOSER_TIMEOUT', 300),
        // Resolving a Drupal site's dependencies can take well over a gigabyte.
        'memory_limit' => env('PILOT_COMPOSER_MEMORY', '2G'),
    ],

    // Lets the agent read Composer-installed code that isn't committed, such as Drupal contrib modules, by
    // downloading the archive composer.lock pins from these hosts and reading files out of it. Nothing is
    // installed or run. Off unless the operator turns it on, as it reaches hosts beyond the repository's own.
    'package_sources' => [
        'enabled' => (bool) env('PILOT_PACKAGE_SOURCES', false),
        'hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('PILOT_PACKAGE_SOURCE_HOSTS', 'codeload.github.com,ftp.drupal.org'))))),
    ],

    // Messages from the Contact support form are emailed here. Leave empty and the form is hidden. With PILOT_OPERATOR_NAME set, the Help page names the operator's support team instead of "whoever runs this installation".
    'support' => [
        'email' => env('PILOT_SUPPORT_EMAIL'),
    ],

    // Shown on the public privacy and terms pages. Self-hosters should set their own: the operator is whoever runs this installation.
    'privacy' => [
        'operator' => env('PILOT_OPERATOR_NAME'),
        'contact' => env('PILOT_PRIVACY_EMAIL'),
        'hosting' => env('PILOT_HOSTING_DESCRIPTION'),
        // A UK company must show its registered name, number and office on its website.
        'legal_name' => env('PILOT_OPERATOR_LEGAL_NAME'),
        'company_number' => env('PILOT_OPERATOR_COMPANY_NUMBER'),
        'registered_office' => env('PILOT_OPERATOR_REGISTERED_OFFICE'),
        'terms_email' => env('PILOT_TERMS_EMAIL'),
        'governing_law' => env('PILOT_GOVERNING_LAW'),
    ],

    // The Monitoring and Testing screens (docs/monitoring.md). Off until the product owner has approved the interface and
    // the checks behind it are built; a demonstration environment turns them on with simulated data.
    'monitoring' => [
        'enabled' => (bool) env('PILOT_MONITORING', false),
    ],

    // The terms people accept (decision A94). Off by default, so an install whose operator hasn't published terms of its
    // own asks for nothing and records nothing.
    'terms' => [
        'required' => (bool) env('PILOT_REQUIRE_TERMS', false),
        // The date shown on the terms page. Change it whenever the wording of resources/views/terms.blade.php changes in a
        // way that matters: everyone is asked to accept again on their next visit, so email owners first as the terms promise.
        'version' => '2026-12-21',
    ],

    // Demonstration data and simulated integrations for preview environments (docs/demo-environments.md, decision A56).
    // Off unless the operator turns it on. When on, Pilot sends nothing to Anthropic, GitHub, GitLab, Jira, hosting or mail
    // providers: every integration is simulated, and background work runs only when someone acts.
    'demo' => [
        'enabled' => (bool) env('PILOT_DEMO', false),
        // The shared password for every test account. Set it as a secret on the preview automation; with none set, the seed
        // command generates one and prints it once in the deployment log.
        'password' => env('PILOT_DEMO_PASSWORD'),
        // Lets testers try sign-up on a preview. Registration is otherwise off whenever demo mode is on.
        'registration' => (bool) env('PILOT_DEMO_REGISTRATION', false),
        // Demo data is never seeded or reset on these hosts, whatever else is set.
        'forbidden_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('PILOT_DEMO_FORBIDDEN_HOSTS', 'pilot.lifna.io'))))),
        // Seconds between the simulated steps of a background operation, so people can watch Pilot work.
        'step_seconds' => (float) env('PILOT_DEMO_STEP_SECONDS', 2),
        // Whether a database was configured at all. Without DB_CONNECTION Laravel quietly falls back to a SQLite file
        // inside the app, which a cloud deployment doesn't keep, so the demo commands refuse instead. Read here because
        // env() returns nothing once the configuration is cached.
        'database_configured' => env('DB_CONNECTION') !== null || env('DB_URL') !== null && env('DB_URL') !== '',
    ],

];
