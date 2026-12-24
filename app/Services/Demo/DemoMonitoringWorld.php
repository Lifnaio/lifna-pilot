<?php

namespace App\Services\Demo;

use App\Enums\MonitorState;

/**
 * The simulated websites and findings behind Monitoring in a demonstration environment. Data only, like DemoWorld, and
 * the same on every load: times are given as "minutes ago" so a preview opened next week still reads naturally.
 * Every site, business and figure is fictional.
 */
final class DemoMonitoringWorld
{
    private const SHOP = 'fernhill/fernhill-drupal';

    private const AUCTIONS = 'fernhill/saltmarsh-auctions';

    private const BROCHURE = 'fernhill/harbour-lane-site';

    /**
     * Sites, and how each check stands on them. `dependencies` is left out: it comes from the repositories' own scans.
     *
     * @return array<string, array{name: string, url: string, hosting: string, repositories: list<string>, environments: list<string>, checked: int, states: array<string, MonitorState>, reasons: array<string, string>}>
     */
    public static function sites(): array
    {
        [$ok, $bad, $unknown, $lost, $no, $paused] = [MonitorState::Healthy, MonitorState::Degraded, MonitorState::Unknown, MonitorState::Disconnected, MonitorState::Unsupported, MonitorState::Paused];

        return [
            'fernhill-shop' => [
                'name' => 'Fernhill Pottery', 'url' => 'https://shop.fernhill-pottery.example', 'hosting' => 'Lifna Cloud', 'repositories' => [self::SHOP], 'environments' => ['Production', 'Staging'], 'checked' => 8,
                'states' => ['secrets' => $ok, 'headers' => $ok, 'access' => $bad, 'queues' => $ok, 'cron' => $ok, 'logs' => $bad, 'performance' => $ok, 'seo' => $bad, 'privacy' => $bad, 'search' => $ok, 'accessibility' => $paused,
                    'revenue' => $bad, 'customer-service' => $bad, 'behaviour' => $bad, 'catalogue' => $ok],
                'reasons' => ['accessibility' => 'Paused by Morgan Ellis while the new theme is built.'],
            ],
            'fernhill-trade' => [
                'name' => 'Fernhill Trade', 'url' => 'https://trade.fernhill-pottery.example', 'hosting' => 'Lifna Cloud', 'repositories' => [self::SHOP], 'environments' => ['Production'], 'checked' => 11,
                'states' => ['secrets' => $ok, 'headers' => $bad, 'cron' => $bad, 'logs' => $paused, 'performance' => $no, 'seo' => $bad, 'search' => $no, 'behaviour' => $no],
                'reasons' => ['logs' => 'Paused by Chris Archer. It shares its logs with the main shop.', 'performance' => 'This site\'s hosting plan doesn\'t report CPU, memory or response times.', 'search' => 'This site has no search.', 'behaviour' => 'This site has no analytics.'],
            ],
            'saltmarsh' => [
                'name' => 'Saltmarsh Auctions', 'url' => 'https://www.saltmarsh-auctions.example', 'hosting' => 'Upsun', 'repositories' => [self::AUCTIONS], 'environments' => ['Production', 'Staging'], 'checked' => 6,
                'states' => ['secrets' => $bad, 'headers' => $bad, 'access' => $ok, 'queues' => $bad, 'cron' => $bad, 'logs' => $ok, 'performance' => $bad, 'privacy' => $paused, 'search' => $bad, 'accessibility' => $bad, 'revenue' => $lost, 'catalogue' => $bad],
                'reasons' => ['privacy' => 'Paused by Chris Archer until the cookie banner is replaced.', 'revenue' => 'The analytics connection stopped working 3 days ago: its access was withdrawn. Reconnect it to carry on.'],
            ],
            'harbour-lane' => [
                'name' => 'Harbour Lane Dental', 'url' => 'https://www.harbourlane-dental.example', 'hosting' => 'Vallic Cloud', 'repositories' => [self::BROCHURE], 'environments' => ['Production'], 'checked' => 14,
                'states' => ['secrets' => $ok, 'headers' => $ok, 'access' => $no, 'queues' => $no, 'cron' => $no, 'logs' => $no, 'performance' => $ok, 'seo' => $ok, 'privacy' => $ok, 'search' => $no, 'accessibility' => $ok,
                    'revenue' => $no, 'customer-service' => $no, 'behaviour' => $no, 'catalogue' => $no],
                'reasons' => array_fill_keys(['access', 'queues', 'cron', 'logs'], 'This is a static brochure site, so there is nothing here to check.')
                    + ['search' => 'This site has no search.'] + array_fill_keys(['revenue', 'customer-service', 'behaviour', 'catalogue'], 'This is a brochure site. It doesn\'t sell anything or keep a catalogue.'),
            ],
            'pilot' => [
                'name' => 'Lifna Pilot', 'url' => 'https://pilot.example', 'hosting' => 'Laravel Cloud', 'repositories' => ['Lifnaio/lifna-pilot', 'Lifnaio/lifna-ui'], 'environments' => ['Production'], 'checked' => 9,
                'states' => ['secrets' => $ok, 'headers' => $ok, 'queues' => $ok, 'cron' => $paused, 'performance' => $no, 'search' => $no, 'revenue' => $no, 'behaviour' => $no, 'catalogue' => $no, 'customer-service' => $no],
                'reasons' => ['cron' => 'Paused by Morgan Ellis.', 'performance' => 'Laravel Cloud doesn\'t report these figures to Pilot.', 'search' => 'This site has no search.']
                    + array_fill_keys(['revenue', 'behaviour', 'catalogue', 'customer-service'], 'This is a web application, not a shop.'),
            ],
            'cloud' => [
                'name' => 'Lifna Cloud', 'url' => 'https://cloud.example', 'hosting' => 'Lifna Cloud', 'repositories' => ['Lifnaio/lifna-core'], 'environments' => ['Production'], 'checked' => 4400,
                'states' => ['headers' => $unknown, 'access' => $lost, 'queues' => $unknown, 'cron' => $unknown, 'logs' => $lost, 'performance' => $lost],
                'reasons' => ['headers' => 'Waiting for the first check.', 'queues' => 'The connector is installed but hasn\'t reported yet.', 'cron' => 'The connector is installed but hasn\'t reported yet.']
                    + array_fill_keys(['access', 'logs'], 'Logz.io refused the token 3 days ago. An owner or admin needs to add a new one.') + ['performance' => 'The hosting connection expired 3 days ago.'],
            ],
            'westbrook' => [
                'name' => 'Westbrook Studio', 'url' => 'https://www.westbrook-studio.example', 'hosting' => 'Not linked', 'repositories' => ['westbrook/brochure-site'], 'environments' => ['Production'], 'checked' => 22,
                'states' => ['seo' => $bad], 'reasons' => [],
            ],
        ];
    }

    /** @return list<array{name: string, what: string, state: MonitorState, last: ?string, note: ?string, repositories: list<string>, business?: bool}> */
    public static function sources(): array
    {
        return [
            ['name' => 'Upsun', 'what' => 'Performance, disk and deployments', 'state' => MonitorState::Healthy, 'last' => '6 minutes ago', 'note' => null, 'repositories' => [self::AUCTIONS]],
            ['name' => 'Drupal connector', 'what' => 'Queues, scheduled jobs and search', 'state' => MonitorState::Healthy, 'last' => '8 minutes ago', 'note' => null, 'repositories' => [self::SHOP, self::AUCTIONS]],
            ['name' => 'Website checks', 'what' => 'SEO, privacy, accessibility and security settings', 'state' => MonitorState::Healthy, 'last' => '3 hours ago', 'note' => null, 'repositories' => [self::SHOP]],
            ['name' => 'Logz.io', 'what' => 'Error logs', 'state' => MonitorState::Disconnected, 'last' => '3 days ago', 'note' => 'Logz.io refused the token for Lifna Cloud. Findings from it stay open until a check works again.', 'repositories' => ['Lifnaio/lifna-core']],
            ['name' => 'Google Search Console', 'what' => 'Search impressions and clicks', 'state' => MonitorState::NotConfigured, 'last' => null, 'note' => 'Not connected for Fernhill Pottery. Connect it to see how the site does in Google.', 'repositories' => [self::SHOP]],
            ['name' => 'Commerce metrics', 'what' => 'Orders and revenue', 'state' => MonitorState::Healthy, 'last' => '22 minutes ago', 'note' => null, 'repositories' => [self::SHOP], 'business' => true],
            ['name' => 'Analytics', 'what' => 'Revenue for Saltmarsh Auctions', 'state' => MonitorState::Disconnected, 'last' => '3 days ago', 'note' => 'Access was withdrawn. No revenue figures have arrived since.', 'repositories' => [self::AUCTIONS], 'business' => true],
        ];
    }

    /**
     * Findings beyond the vulnerable packages, which come from the simulated GitHub like the real thing. `first` and
     * `last` are minutes ago. `scenario` names the seeded task that works on it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function findings(): array
    {
        $hour = 60;
        $day = 1440;
        $giftCard = ['ref' => 'a41c7de', 'what' => 'Gift card balance on the basket page', 'when' => 2 * $day + 190];

        return [
            'exposed-key' => [
                'title' => 'A payment key may have been committed', 'severity' => 'critical', 'category' => 'security', 'capability' => 'secrets', 'kind' => 'configuration', 'repositories' => [self::AUCTIONS],
                'summary' => 'A string that looks like a live payment provider key is in a settings file on the main branch.', 'first' => 5 * $hour, 'last' => 35, 'count' => 4, 'source' => 'Repository files',
                'evidence' => [['File', 'web/sites/default/settings.payments.php, line 14'], ['What was found', 'sk_live_•••••••••••• (masked; Pilot never stores the value)'], ['Added in', 'commit 7be20c1, 2 days ago']],
                'components' => ['web/sites/default/settings.payments.php'],
                'impact' => 'Anyone who can read the repository could use the key. Removing the line isn\'t enough, because the key stays in the Git history.',
                'causes' => [['A key was pasted in while testing and committed by accident.', 'Likely'], ['It is a test key that only looks live.', 'Possible']],
                'steps' => ['Replace the key with the payment provider now. A person has to do this.', 'Create a task to read the key from an environment variable.', 'Check the provider\'s activity log for use you don\'t recognise.'],
                'verify' => 'The file no longer holds a key, and someone confirms the old one was cancelled.',
            ],
            'failed-sign-ins' => [
                'title' => 'Many failed sign-ins in a short time', 'severity' => 'high', 'category' => 'security', 'capability' => 'access', 'kind' => 'infrastructure', 'site' => 'fernhill-shop', 'environment' => 'Production', 'status' => 'acknowledged', 'by' => 'Morgan Ellis',
                'summary' => '1,240 sign-ins failed in 40 minutes. A usual hour has about 15.', 'first' => 9 * $hour, 'last' => 8 * $hour, 'count' => 3, 'source' => 'Application logs',
                'evidence' => [['Failed sign-ins', '1,240 in 40 minutes'], ['Usual', 'About 15 an hour'], ['Accounts tried', '212'], ['Successful sign-ins in the burst', 'None']], 'components' => ['/user/login'],
                'impact' => 'No account was opened. A longer attempt could guess a weak password or slow the site down.',
                'causes' => [['Someone is trying passwords from another site\'s leak.', 'Likely']], 'steps' => ['Ask your host to limit requests to the sign-in page.', 'Check that staff accounts use two-factor authentication.'],
                'verify' => 'Failed sign-ins stay under 60 an hour for a day.', 'history' => [14, 11, 18, 12, 15, 16, 640, 600, 22, 14, 13, 12],
            ],
            'certificate-expiry' => [
                'title' => 'The HTTPS certificate expires in 12 days', 'severity' => 'medium', 'category' => 'security', 'capability' => 'headers', 'kind' => 'infrastructure', 'site' => 'fernhill-trade', 'environment' => 'Production',
                'summary' => 'Automatic renewal has failed twice. Visitors would see a warning page once it expires.', 'first' => 2 * $day, 'last' => 3 * $hour, 'count' => 3, 'source' => 'Website check',
                'evidence' => [['Certificate for', 'trade.fernhill-pottery.example'], ['Expires', 'In 12 days'], ['Renewal attempts', '2, both failed'], ['Reason given', 'The domain\'s DNS record doesn\'t point at the host']],
                'impact' => 'Browsers block a site whose certificate has expired.', 'causes' => [['The DNS record was changed when the domain moved last week.', 'Likely']],
                'steps' => ['Ask whoever manages the domain to point it back at the host.', 'Ask the host to renew the certificate.'], 'verify' => 'The site serves a certificate with more than 30 days left.',
            ],
            'missing-csp' => [
                'title' => 'No Content-Security-Policy header', 'severity' => 'low', 'category' => 'security', 'capability' => 'headers', 'kind' => 'opportunity', 'site' => 'saltmarsh', 'environment' => 'Production',
                'summary' => 'The site doesn\'t tell browsers which scripts may run, so an injected script would not be stopped.', 'first' => 24 * $day, 'last' => 3 * $hour, 'count' => 24, 'source' => 'Website check',
                'evidence' => [['Page checked', 'https://www.saltmarsh-auctions.example/'], ['Header', 'content-security-policy: not sent'], ['Other headers', 'HSTS, nosniff and framing are in place']],
                'impact' => 'Nothing is wrong today. The header limits the damage if a script is ever injected.', 'steps' => ['Create a task to add the header in report-only mode first.', 'Turn it on once a week of reports is clean.'], 'verify' => 'The header is sent on every page.',
            ],

            'bid-queue-backlog' => [
                'title' => 'Bid notifications are queuing faster than they are sent', 'severity' => 'high', 'category' => 'operations', 'capability' => 'queues', 'kind' => 'infrastructure', 'site' => 'saltmarsh', 'environment' => 'Production',
                'summary' => '4,812 jobs are waiting and the oldest has waited 47 minutes. The backlog has grown for 5 hours.', 'first' => 5 * $hour, 'last' => 6, 'count' => 20, 'source' => 'Drupal connector',
                'evidence' => [['Waiting', '4,812 jobs'], ['Oldest job', '47 minutes'], ['Arriving', '38 a minute'], ['Finishing', '22 a minute'], ['Workers', '1 of 2 running']], 'components' => ['Queue: saltmarsh_bid_notifications', 'Worker 2'],
                'impact' => 'Bidders hear they have been outbid up to 47 minutes late, which matters most when an auction is about to close.',
                'causes' => [['The second worker stopped 5 hours ago and didn\'t restart.', 'Likely'], ['The email service is answering more slowly than usual.', 'Possible']],
                'steps' => ['Restart the second worker on Upsun.', 'If the backlog isn\'t falling after 15 minutes, investigate how long each job takes.'], 'verify' => 'The oldest job has waited under 5 minutes for an hour.',
                'history' => [120, 95, 110, 140, 610, 1180, 1760, 2390, 2980, 3570, 4200, 4812], 'deployments' => [['ref' => 'c0912fa', 'what' => 'Send outbid emails in batches', 'when' => 5 * $hour + 20]],
            ],
            'trade-cron-missed' => [
                'title' => 'Scheduled jobs haven\'t run for 9 hours', 'severity' => 'high', 'category' => 'operations', 'capability' => 'cron', 'kind' => 'infrastructure', 'site' => 'fernhill-trade', 'environment' => 'Production',
                'summary' => 'Cron is set to run every hour, but nothing has reported a run since early this morning.', 'first' => 8 * $hour, 'last' => 11, 'count' => 9, 'source' => 'Drupal connector',
                'evidence' => [['Schedule', 'Every hour, with 15 minutes\' tolerance'], ['Last run', '9 hours ago, and it worked'], ['Runs missed', '9'], ['Attempts since', 'None: cron isn\'t starting at all']], 'components' => ['Cron: system_cron'],
                'impact' => 'Price lists aren\'t being refreshed and order emails to trade customers aren\'t going out.', 'causes' => [['The host\'s scheduler was turned off when the site moved to a new container.', 'Likely']],
                'steps' => ['Check the scheduler is on for this environment.', 'Run cron once by hand and check it finishes.'], 'verify' => 'Two runs in a row start on time and finish.',
                'deployments' => [['ref' => '5d2f0ab', 'what' => 'Move Trade to its own container', 'when' => 9 * $hour + 25]],
            ],
            'close-lots-failing' => [
                'title' => 'The job that closes lots starts but fails', 'severity' => 'high', 'category' => 'operations', 'capability' => 'cron', 'kind' => 'code', 'site' => 'saltmarsh', 'environment' => 'Production', 'status' => 'investigating', 'by' => 'Chris Archer',
                'summary' => 'It has run on time 6 times and failed each time, after about 30 seconds.', 'first' => 95, 'last' => 6, 'count' => 6, 'source' => 'Drupal connector',
                'evidence' => [['Schedule', 'Every 15 minutes'], ['Last attempt', '6 minutes ago, failed after 31 seconds'], ['Last success', '1 hour 50 minutes ago'], ['Exit message', 'Maximum execution time of 30 seconds exceeded']], 'components' => ['saltmarsh_lots_cron()', 'web/modules/custom/saltmarsh_lots/src/LotCloser.php'],
                'impact' => '14 lots that should have ended still accept bids.', 'causes' => [['Lots are closed one at a time and today\'s sale has more than usual.', 'Likely'], ['The bids table is missing an index.', 'Possible']],
                'steps' => ['Close the 14 lots by hand so nobody bids on them.', 'Create a task to close lots in batches.'], 'verify' => 'Three runs in a row finish in under 20 seconds.',
            ],
            'gift-card-exception' => [
                'title' => 'Gift card balance fails on an empty basket', 'severity' => 'high', 'category' => 'operations', 'capability' => 'logs', 'kind' => 'code', 'site' => 'fernhill-shop', 'environment' => 'Production',
                'summary' => 'The same error has been logged 318 times since the last deployment. It wasn\'t there before.', 'first' => 2 * $day + 170, 'last' => 8, 'count' => 318, 'source' => 'Logz.io',
                'evidence' => [['Error', 'TypeError: getBalance(): Argument #1 ($order) must be of type OrderInterface, null given'], ['First seen', '20 minutes after deployment a41c7de'], ['Rate', 'About 6 an hour'], ['Page', '/basket']],
                'components' => ['web/modules/custom/fernhill_giftcard/src/BalanceCalculator.php, line 48', '/basket'],
                'sample' => "TypeError: Drupal\\fernhill_giftcard\\BalanceCalculator::getBalance(): Argument #1 (\$order) must be of type OrderInterface, null given\n  at web/modules/custom/fernhill_giftcard/src/BalanceCalculator.php:48\n  request: GET /basket?[removed]\n  customer: [email removed]  ip: [address removed]",
                'impact' => 'People who open an empty basket see an error page. About 6 people an hour.', 'causes' => [['The deployment two days ago reads the balance before checking there is an order.', 'Likely']],
                'steps' => ['Create a task to handle a basket with no order.'], 'verify' => 'The error isn\'t logged for 24 hours.', 'history' => [0, 0, 0, 0, 12, 41, 38, 44, 47, 45, 46, 45], 'deployments' => [$giftCard],
            ],
            'disk-filling' => [
                'title' => 'Disk is filling up on app', 'severity' => 'medium', 'category' => 'operations', 'capability' => 'performance', 'kind' => 'infrastructure', 'site' => 'saltmarsh', 'environment' => 'Production',
                'summary' => 'The files disk is 84% full. At the last week\'s growth it fills in about 11 days.', 'first' => 3 * $day, 'last' => 6, 'count' => 280, 'source' => 'Upsun',
                'evidence' => [['Used', '42.1 GB of 50 GB'], ['Growing by', '0.7 GB a day'], ['Fills in', 'About 11 days'], ['Largest folder', 'Lot photographs, 31 GB']], 'components' => ['app: /web/sites/default/files'],
                'impact' => 'Uploading lot photographs stops when the disk is full.', 'causes' => [['Original photographs are kept as well as the resized copies.', 'Likely']],
                'steps' => ['Add disk space on Upsun, or', 'Create a task to stop keeping originals over 10 MB.'], 'verify' => 'The disk is under 75% full.', 'history' => [71, 72, 73, 75, 76, 77, 78, 80, 81, 82, 83, 84],
            ],
            'ledger-exception' => [
                'title' => 'Rounding warning when invoices are exported', 'severity' => 'medium', 'category' => 'operations', 'capability' => 'logs', 'kind' => 'code', 'repositories' => ['Lifnaio/billing-ledger'],
                'summary' => 'The nightly export logs a rounding warning for 3 invoices.', 'first' => 4 * $day, 'last' => 14 * $hour, 'count' => 4, 'source' => 'Application logs',
                'evidence' => [['Warning', 'Line total differs from invoice total by 0.01'], ['Invoices affected', '3']], 'impact' => 'The totals are right. The warning hides others in the log.', 'steps' => ['Investigate which rounding rule the export should use.'], 'verify' => 'The export runs without the warning.',
            ],

            'canonical-staging' => [
                'title' => 'Product pages name the staging site as their canonical address', 'severity' => 'medium', 'category' => 'website', 'capability' => 'seo', 'kind' => 'configuration', 'site' => 'fernhill-shop', 'environment' => 'Production', 'scenario' => 'monitoring_canonical',
                'summary' => '212 product pages told search engines to list the staging site instead.', 'first' => 7 * $day, 'last' => 1 * $day + 180, 'count' => 6, 'source' => 'Website check',
                'evidence' => [['Page', '/shop/stoneware-mug'], ['Canonical address', 'https://staging.fernhill-pottery.example/shop/stoneware-mug'], ['Expected', 'https://shop.fernhill-pottery.example/shop/stoneware-mug'], ['Pages affected', '212']],
                'components' => ['Metatag defaults for products'], 'impact' => 'Search engines may drop these pages in favour of a site they can\'t reach.', 'causes' => [['Settings exported from staging included its address.', 'Likely']],
                'steps' => ['The fix is merged. Wait for the next daily check, or check again now.'], 'verify' => 'All 212 pages name the live address.',
            ],
            'noindex-removed' => [
                'title' => 'The gifts section was hidden from search engines', 'severity' => 'high', 'category' => 'website', 'capability' => 'seo', 'kind' => 'content', 'site' => 'fernhill-shop', 'environment' => 'Production', 'status' => 'resolved', 'by' => 'the daily check', 'changed' => 20 * $hour,
                'summary' => '18 pages had a noindex setting that wasn\'t there the week before.', 'first' => 4 * $day, 'last' => 2 * $day, 'count' => 2, 'source' => 'Website check',
                'evidence' => [['Pages affected', '18, all under /gifts'], ['Setting', 'robots: noindex']], 'impact' => 'The pages would have dropped out of search results.', 'causes' => [['An editor changed the section\'s search setting.', 'Confirmed']],
                'steps' => ['An editor changed it back. No code change was needed.'], 'verify' => 'The daily check found no noindex on these pages.',
            ],
            'robots-changed' => [
                'title' => 'robots.txt now blocks the price list', 'severity' => 'low', 'category' => 'website', 'capability' => 'seo', 'kind' => 'false_positive', 'site' => 'fernhill-trade', 'environment' => 'Production', 'status' => 'dismissed', 'by' => 'Morgan Ellis', 'changed' => 3 * $day, 'reason' => 'We asked for this. Trade prices shouldn\'t be in Google.',
                'summary' => 'A new rule stops search engines reading /price-list.', 'first' => 4 * $day, 'last' => 4 * $day, 'count' => 1, 'source' => 'Website check', 'evidence' => [['Added line', 'Disallow: /price-list']], 'steps' => ['Nothing to do.'],
            ],
            'trade-broken-links' => [
                'title' => '9 links lead to pages that no longer exist', 'severity' => 'low', 'category' => 'website', 'capability' => 'seo', 'kind' => 'content', 'site' => 'fernhill-trade', 'environment' => 'Production',
                'summary' => 'Links in the delivery and returns pages still point at last year\'s PDFs.', 'first' => 12 * $day, 'last' => 3 * $hour, 'count' => 12, 'source' => 'Website check',
                'evidence' => [['Pages with broken links', '/delivery, /returns'], ['Example', '/files/delivery-2025.pdf answers 404']], 'impact' => 'Customers can\'t open the documents.', 'steps' => ['Ask an editor to update the 9 links.'], 'verify' => 'The next check finds no broken links on these pages.',
            ],
            'westbrook-titles' => [
                'title' => 'Two pages share the same title', 'severity' => 'low', 'category' => 'website', 'capability' => 'seo', 'kind' => 'content', 'site' => 'westbrook', 'environment' => 'Production',
                'summary' => 'Our work and Case studies are both titled "Westbrook Studio".', 'first' => 6 * $day, 'last' => 4 * $hour, 'count' => 6, 'source' => 'Website check', 'evidence' => [['Pages', '/work and /case-studies']], 'steps' => ['Give each page its own title.'], 'verify' => 'Each page has its own title.',
            ],
            'tracker-before-consent' => [
                'title' => 'A new cookie is set before anyone gives consent', 'severity' => 'high', 'category' => 'website', 'capability' => 'privacy', 'kind' => 'configuration', 'site' => 'fernhill-shop', 'environment' => 'Production',
                'summary' => 'A marketing cookie from a third party appears as soon as the home page opens, and stays after Reject.', 'first' => 2 * $day + 60, 'last' => 3 * $hour, 'count' => 3, 'source' => 'Website check in a test browser',
                'evidence' => [['Cookie', '_adtrail_id'], ['Set by', 'cdn.adtrail.example'], ['Before consent', 'Set'], ['After Reject', 'Still set'], ['Kept for', '13 months']], 'components' => ['Third-party script: cdn.adtrail.example/t.js', 'Tag container'],
                'impact' => 'This may break the rules on consent. A person who knows your obligations should review it.', 'causes' => [['A tag added in the last deployment isn\'t tied to the consent banner.', 'Likely'], ['The tag was added directly in the tag manager.', 'Possible']],
                'steps' => ['Turn the tag off until it waits for consent.', 'Create a task to load it only after someone accepts marketing cookies.'], 'verify' => 'The cookie is absent before consent and after Reject.', 'deployments' => [$giftCard],
            ],
            'lot-index-failed' => [
                'title' => 'New lots aren\'t reaching the search index', 'severity' => 'high', 'category' => 'website', 'capability' => 'search', 'kind' => 'code', 'site' => 'saltmarsh', 'environment' => 'Production', 'scenario' => 'monitoring_search',
                'summary' => '386 lots failed to index overnight, so people can\'t find them by searching.', 'first' => 16 * $hour, 'last' => 25, 'count' => 16, 'source' => 'Drupal connector',
                'evidence' => [['Waiting to be indexed', '386 lots'], ['Last complete index', '16 hours ago'], ['Error from Solr', 'unknown field "ss_reserve_status"'], ['Expected result check', '"longcase clock" should find lot 2207: not found']], 'components' => ['Search API index: lots', 'web/modules/custom/saltmarsh_search'],
                'impact' => 'Today\'s new lots only appear when browsing.', 'causes' => [['A field was added in code but not to the Solr schema.', 'Likely']], 'steps' => ['Follow the task below.'], 'verify' => 'Nothing is waiting to be indexed and "longcase clock" finds lot 2207.',
                'history' => [0, 0, 0, 0, 0, 0, 64, 131, 190, 262, 330, 386],
            ],
            'slow-search' => [
                'title' => 'Searches for "glaze" take over 2 seconds', 'severity' => 'low', 'category' => 'website', 'capability' => 'search', 'kind' => 'opportunity', 'site' => 'fernhill-shop', 'environment' => 'Production', 'status' => 'snoozed', 'by' => 'Chris Archer', 'snooze_days' => 9,
                'summary' => 'One common search is much slower than the rest.', 'first' => 10 * $day, 'last' => 1 * $day, 'count' => 10, 'source' => 'Drupal connector', 'evidence' => [['Search', 'glaze'], ['Time', '2.3 seconds, against 0.2 usually']], 'steps' => ['Look again after the search upgrade.'], 'verify' => 'The search takes under half a second.',
            ],
            'missing-alt' => [
                'title' => '64 lot photographs have no text alternative', 'severity' => 'medium', 'category' => 'website', 'capability' => 'accessibility', 'kind' => 'content', 'site' => 'saltmarsh', 'environment' => 'Production',
                'summary' => 'People using a screen reader hear a file name instead of what is for sale.', 'first' => 6 * $day, 'last' => 1 * $day, 'count' => 2, 'source' => 'Accessibility check in a test browser',
                'evidence' => [['Rule', 'Images must have alternative text (WCAG 1.1.1)'], ['Images affected', '64 on 22 pages'], ['Example', '/lots/2207: IMG_4471.jpg']], 'impact' => 'Some bidders can\'t tell what a lot is.', 'causes' => [['The consignor import doesn\'t fill in the description.', 'Possible']],
                'steps' => ['Ask an editor to describe the 64 photographs.', 'Investigate whether the import can fill in a first description.'], 'verify' => 'The weekly check finds no image without a text alternative.',
            ],

            'revenue-drop' => [
                'title' => 'Revenue is well below the usual range', 'severity' => 'high', 'category' => 'business', 'capability' => 'revenue', 'kind' => 'business', 'site' => 'fernhill-shop', 'environment' => 'Production',
                'summary' => 'Yesterday took £1,940. The same weekday over the last 4 weeks averaged £2,950.', 'first' => 2 * $day, 'last' => 22, 'count' => 2, 'source' => 'Commerce metrics',
                'evidence' => [['Yesterday', '£1,940, 34% lower'], ['Orders', '41, against 60'], ['Average order', '£47, against £49'], ['Baskets that reach payment', '52%, against 71%']],
                'impact' => 'About £1,000 a day at the current rate.', 'causes' => [['The basket error that began with the same deployment.', 'Possible'], ['A quieter week after a sale.', 'Possible']],
                'steps' => ['Fix the gift card error first, then see if revenue recovers.', 'Compare with last year\'s week before changing anything else.'], 'verify' => 'Two days in a row within 10% of the usual range.',
                'history' => [2900, 3010, 2870, 2940, 3120, 2980, 3050, 2890, 2960, 2910, 2010, 1940], 'deployments' => [$giftCard],
            ],
            'gift-card-complaints' => [
                'title' => 'More people are asking about gift card balances', 'severity' => 'medium', 'category' => 'business', 'capability' => 'customer-service', 'kind' => 'business', 'site' => 'fernhill-shop', 'status' => 'acknowledged', 'by' => 'Chris Archer',
                'summary' => '17 support requests this week mention a gift card. A usual week has 2.', 'first' => 2 * $day, 'last' => 5 * $hour, 'count' => 17, 'source' => 'Help desk totals',
                'evidence' => [['Requests about gift cards', '17 this week, against 2'], ['Common wording', '"error when I open my basket"'], ['Conversations stored', 'None. Pilot keeps totals and themes only']], 'impact' => 'About 4 hours of support time this week.', 'causes' => [['The same basket error.', 'Likely']],
                'steps' => ['Link this to the gift card error.', 'Give the support team a holding reply.'], 'verify' => 'Under 4 requests in a week.', 'deployments' => [$giftCard],
            ],
            'mobile-drop-off' => [
                'title' => 'More people on phones leave at the delivery step', 'severity' => 'medium', 'category' => 'business', 'capability' => 'behaviour', 'kind' => 'opportunity', 'site' => 'fernhill-shop', 'environment' => 'Production',
                'summary' => '46% of people on phones stop at delivery details, against 29% on computers.', 'first' => 9 * $day, 'last' => 1 * $day, 'count' => 9, 'source' => 'Analytics totals',
                'evidence' => [['Phones', '46% leave'], ['Computers', '29% leave'], ['People counted', '3,180 this week, totals only']], 'components' => ['/checkout/delivery'], 'impact' => 'Matching the computer figure would mean about 12 more orders a week.', 'causes' => [['The postcode lookup button sits below the keyboard.', 'Possible']],
                'steps' => ['Add a browser journey for checkout on a phone.', 'Investigate the delivery step at 390 px.'], 'verify' => 'The gap between phones and computers is under 8 points.',
            ],
            'consignor-import' => [
                'title' => 'The consignor import is rejecting lots', 'severity' => 'high', 'category' => 'business', 'capability' => 'catalogue', 'kind' => 'content', 'site' => 'saltmarsh', 'environment' => 'Production',
                'summary' => '73 of 410 lots were left out of last night\'s import because their estimate has no currency.', 'first' => 15 * $hour, 'last' => 15 * $hour, 'count' => 1, 'source' => 'Custom rule: estimate has a currency',
                'evidence' => [['Imported', '337 of 410 lots'], ['Rejected', '73'], ['Rule', 'Every estimate needs a currency'], ['From', 'One consignor\'s spreadsheet']], 'components' => ['Import: consignor_lots'], 'impact' => '73 lots are missing from Friday\'s sale.', 'causes' => [['The consignor changed the column heading.', 'Likely']],
                'steps' => ['Ask the consignor for a corrected file and run the import again.', 'If it happens again, create a task to accept both headings.'], 'verify' => 'An import finishes with nothing rejected.',
            ],

            'checkout-journey' => [
                'title' => 'Checkout can\'t be completed on staging', 'severity' => 'critical', 'category' => 'testing', 'capability' => 'regressions', 'kind' => 'code', 'site' => 'fernhill-shop', 'environment' => 'Staging', 'run' => 'run-1042',
                'summary' => 'The Continue to payment button never becomes active, so the test order stops at delivery.', 'first' => 2 * $hour, 'last' => 40, 'count' => 3, 'source' => 'Browser journey: Complete a test checkout',
                'evidence' => [['Failed step', '6 of 8: press Continue to payment'], ['Expected', 'The payment page opens'], ['What happened', 'The button stayed disabled for 30 seconds'], ['Tested commit', 'e93b1c7 on main']], 'components' => ['/checkout/delivery', 'web/themes/custom/fernhill/js/delivery.js'],
                'impact' => 'If this reaches production, nobody can pay.', 'causes' => [['The delivery form waits for a postcode check that no longer answers.', 'Likely']], 'steps' => ['Don\'t release e93b1c7 to production.', 'Create a task to fix the delivery step.'], 'verify' => 'The journey passes twice in a row.',
                'deployments' => [['ref' => 'e93b1c7', 'what' => 'New delivery postcode check (staging)', 'when' => 2 * $hour + 25]],
                'comparison' => ['kind' => 'journey', 'good' => ['label' => 'Last known good', 'commit' => 'b70d114', 'when' => 1 * $day, 'shot' => 'checkout-good', 'facts' => [['Result', 'Passed, 8 of 8 steps'], ['Time', '24.1 seconds']]],
                    'current' => ['label' => 'Now', 'commit' => 'e93b1c7', 'when' => 40, 'shot' => 'checkout-broken', 'facts' => [['Result', 'Failed at step 6 of 8'], ['Time', '48.7 seconds, then stopped']]]],
            ],
            'lot-page-visual' => [
                'title' => 'The bid button moved below the photographs', 'severity' => 'medium', 'category' => 'testing', 'capability' => 'regressions', 'kind' => 'code', 'site' => 'saltmarsh', 'environment' => 'Staging', 'run' => 'run-1039', 'baseline' => true,
                'summary' => 'The lot page looks different from its approved picture: 11.8% of it changed.', 'first' => 6 * $hour, 'last' => 6 * $hour, 'count' => 1, 'source' => 'Visual comparison: lot page at 1280 px',
                'evidence' => [['Changed', '11.8% of the page. The limit is 0.5%'], ['Approved picture', 'From commit 41aa9d0, approved by Priya Shah'], ['Tested commit', '9f6e2b8 on main']], 'components' => ['/lots/2207', 'Lot page layout'],
                'impact' => 'People have to scroll before they can bid.', 'causes' => [['A grid change in the theme\'s last release.', 'Likely']], 'steps' => ['If the change is wrong, create a task.', 'If it was meant, accept the new picture. It is never accepted automatically.'], 'verify' => 'The page matches its approved picture.',
                'deployments' => [['ref' => '9f6e2b8', 'what' => 'Larger lot photographs (staging)', 'when' => 6 * $hour + 30]],
                'comparison' => ['kind' => 'visual', 'good' => ['label' => 'Approved picture', 'commit' => '41aa9d0', 'when' => 11 * $day, 'shot' => 'lot-good', 'facts' => [['Approved by', 'Priya Shah']]],
                    'current' => ['label' => 'Now', 'commit' => '9f6e2b8', 'when' => 6 * $hour, 'shot' => 'lot-moved', 'facts' => [['Difference', '11.8%']]]],
            ],
            'lot-list-slower' => [
                'title' => 'The lot list loads more slowly than last week', 'severity' => 'medium', 'category' => 'testing', 'capability' => 'regressions', 'kind' => 'code', 'site' => 'saltmarsh', 'environment' => 'Staging', 'run' => 'run-1039', 'status' => 'acknowledged', 'by' => 'Chris Archer',
                'summary' => 'The page takes 2.9 seconds to show its main content, up from 1.4.', 'first' => 1 * $day, 'last' => 6 * $hour, 'count' => 4, 'source' => 'Browser journey: Browse the catalogue',
                'evidence' => [['Main content shown', '2.9 seconds, against 1.4'], ['Runs compared', 'The last 4 against the 10 before'], ['Page size', '4.8 MB, against 1.9 MB']], 'components' => ['/lots'], 'impact' => 'Slower pages lose bidders, on phones most of all.', 'causes' => [['The larger lot photographs aren\'t resized.', 'Likely']],
                'steps' => ['Investigate the photograph sizes on the lot list.'], 'verify' => 'Three runs under 1.8 seconds.', 'history' => [1.4, 1.5, 1.4, 1.3, 1.4, 1.4, 1.5, 1.4, 2.7, 2.8, 2.9, 2.9],
                'comparison' => ['kind' => 'numbers', 'good' => ['label' => 'Last known good', 'commit' => '41aa9d0', 'when' => 2 * $day, 'facts' => [['Main content shown', '1.4 seconds'], ['Page size', '1.9 MB'], ['Requests', '38']]],
                    'current' => ['label' => 'Now', 'commit' => '9f6e2b8', 'when' => 6 * $hour, 'facts' => [['Main content shown', '2.9 seconds'], ['Page size', '4.8 MB'], ['Requests', '41']]]],
            ],
        ];
    }
}
