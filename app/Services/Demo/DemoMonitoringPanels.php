<?php

namespace App\Services\Demo;

/**
 * What each simulated check collected on each simulated site: the figures, charts and tables on a capability's page.
 * There is one for every check DemoMonitoringWorld says is reporting, and a test keeps the two in step.
 */
final class DemoMonitoringPanels
{
    /** @return array{updated: string, environment: string, blocks: list<array<string, mixed>>}|null */
    public static function for(string $site, string $capability): ?array
    {
        $panel = self::all()[$capability][$site] ?? null;

        return $panel ? ['updated' => $panel[0], 'environment' => 'Production', 'blocks' => array_slice($panel, 1)] : null;
    }

    /** @return array<string, array<string, list<mixed>>> by capability and site: when it was last read, then its blocks */
    public static function all(): array
    {
        $hours = array_map(fn (int $hour) => sprintf('%02d:00', $hour), range(0, 22, 2));
        $days = ['12 days ago', '11 days ago', '10 days ago', '9 days ago', '8 days ago', '7 days ago', '6 days ago', '5 days ago', '4 days ago', '3 days ago', '2 days ago', 'Yesterday'];
        $weeks = array_map(fn (int $week) => $week === 0 ? 'This week' : $week.' '.($week === 1 ? 'week' : 'weeks').' ago', range(7, 0));

        return [
            'queues' => [
                'saltmarsh' => ['6 minutes ago',
                    self::stats([['Waiting', '4,871'], ['Running', '1'], ['Failed today', '23'], ['Oldest waiting', '47 min']]),
                    self::chart('Jobs waiting', 'line', $hours, [['Bid notifications', [120, 95, 110, 140, 610, 1180, 1760, 2390, 2980, 3570, 4200, 4812], 'ink'], ['Everything else', [40, 38, 52, 47, 61, 58, 44, 49, 55, 60, 57, 59], 'grey']], 'Bid notifications have grown for five hours. The other queues are steady.'),
                    self::table('Queues', ['Queue', 'Waiting', 'Running', 'Failed', 'Oldest', 'Arriving and finishing', 'Time to clear'], [
                        [self::cell('Bid notifications', 'Drupal queue', 'warning'), '4,812', '1', '19', '47 min', '38 and 22 a minute', 'Growing, so it won\'t clear'],
                        [self::cell('Lot photographs', 'Drupal queue', 'success'), '52', '0', '4', '3 min', '6 and 9 a minute', 'About 17 min'],
                        [self::cell('Invoice emails', 'Symfony Messenger', 'success'), '7', '0', '0', '40 sec', '1 and 4 a minute', 'About 2 min'],
                        [self::cell('Search index', 'Search API', 'warning'), '386', '0', 'Not reported', '16 hours', 'Not reported', 'Can\'t be measured'],
                    ]),
                    self::table('How long jobs take', ['Queue', 'Average', 'Slowest 5%', 'Slowest 1%', 'Retried today'], [['Bid notifications', '2.6 sec', '6.1 sec', '14.0 sec', '61'], ['Lot photographs', '4.9 sec', '9.8 sec', '17.2 sec', '4'], ['Invoice emails', '0.8 sec', '1.4 sec', '2.0 sec', '0']]),
                    self::table('Workers', ['Worker', 'State', 'Last heard from'], [['app-worker-1', self::cell('Running', tone: 'success'), '20 seconds ago'], ['app-worker-2', self::cell('Stopped', tone: 'danger'), '5 hours ago']]),
                ],
                'fernhill-shop' => ['8 minutes ago',
                    self::stats([['Waiting', '3'], ['Running', '0'], ['Failed today', '0'], ['Oldest waiting', '12 sec']]),
                    self::table('Queues', ['Queue', 'Waiting', 'Running', 'Failed', 'Oldest', 'Arriving and finishing', 'Time to clear'], [
                        [self::cell('Order emails', 'Drupal queue', 'success'), '3', '0', '0', '12 sec', '2 and 9 a minute', 'Under a minute'], [self::cell('Stock updates', 'Runs with cron', 'success'), '0', '0', '0', 'None', '1 and 1 a minute', 'Nothing waiting'],
                    ]),
                ],
                'pilot' => ['9 minutes ago',
                    self::stats([['Waiting', '1'], ['Running', '2'], ['Failed today', '0'], ['Oldest waiting', '4 sec']]),
                    self::table('Queues', ['Queue', 'Waiting', 'Running', 'Failed', 'Oldest', 'Arriving and finishing', 'Time to clear'], [[self::cell('default', 'Laravel queue', 'success'), '1', '2', '0', '4 sec', '14 and 15 a minute', 'Under a minute']]),
                ],
            ],
            'cron' => [
                'fernhill-trade' => ['11 minutes ago',
                    self::callout('danger', 'Cron isn\'t running', 'Nothing has tried to run for 9 hours. This isn\'t a failing job: the schedule exists, but nothing is starting it.'),
                    self::cronTable([
                        [self::cell('All Drupal jobs', 'Every hour', 'danger'), 'Not running', '9 hours ago', '9 hours ago', '8 hours ago (missed)', '14 sec'],
                    ]),
                    self::table('Recent runs', ['When', 'Result', 'Took'], [['Since 9 hours ago', self::cell('9 runs missed', tone: 'danger'), 'None'], ['9 hours ago', self::cell('Worked', tone: 'success'), '14 sec'], ['10 hours ago', self::cell('Worked', tone: 'success'), '13 sec'], ['11 hours ago', self::cell('Worked', tone: 'success'), '14 sec']]),
                ],
                'saltmarsh' => ['6 minutes ago',
                    self::callout('warning', 'Cron is running, but one job fails every time', 'The schedule is working. The job that closes lots stops after 30 seconds.'),
                    self::cronTable([
                        [self::cell('Close finished lots', 'Every 15 minutes', 'danger'), 'Failing', '1 hour 50 min ago', '6 min ago', 'In 9 min', '31 sec, usually 12'],
                        [self::cell('Import consignor lots', 'Daily at 02:00', 'warning'), 'Finished with errors', '15 hours ago', '15 hours ago', 'Tonight at 02:00', '6 min 20 sec'],
                        [self::cell('Refresh the sitemap', 'Every 6 hours', 'success'), 'Working', '2 hours ago', '2 hours ago', 'In 4 hours', '48 sec'],
                        [self::cell('Send sale reminders', 'Daily at 08:00', 'warning'), 'Overlapped once', '9 hours ago', '9 hours ago', 'Tomorrow at 08:00', '22 min, usually 7'],
                    ]),
                    self::table('Recent runs of Close finished lots', ['When', 'Result', 'Took'], [['6 minutes ago', self::cell('Failed', 'Maximum execution time exceeded', 'danger'), '31 sec'], ['21 minutes ago', self::cell('Failed', 'Maximum execution time exceeded', 'danger'), '30 sec'], ['36 minutes ago', self::cell('Failed', 'Maximum execution time exceeded', 'danger'), '31 sec'], ['1 hour 50 min ago', self::cell('Worked', tone: 'success'), '27 sec']]),
                ],
                'fernhill-shop' => ['8 minutes ago', self::cronTable([
                    [self::cell('All Drupal jobs', 'Every 15 minutes', 'success'), 'Working', '8 min ago', '8 min ago', 'In 7 min', '9 sec'], [self::cell('Stock sync', 'Every hour', 'success'), 'Working', '23 min ago', '23 min ago', 'In 37 min', '41 sec'],
                ])],
            ],
            'logs' => [
                'fernhill-shop' => ['8 minutes ago',
                    self::stats([['Errors today', '147'], ['Usual day', '9'], ['New kinds of error', '1'], ['Warnings today', '62']]),
                    self::chart('Errors a day', 'bar', $days, [['Known errors', [8, 11, 7, 9, 10, 8, 12, 9, 8, 10, 9, 9], 'grey'], ['New since the last deployment', [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 42, 138], 'danger']], 'One new error began two days ago and now makes up most of them.'),
                    self::table('Errors, grouped', ['Error', 'Level', 'Times', 'First seen', 'Last seen', 'Where', 'After deployment'], [
                        [self::cell('getBalance(): argument must be of type OrderInterface', 'New', 'danger'), 'Error', '318', '2 days ago', '8 min ago', '/basket', self::cell('a41c7de', mono: true)],
                        [self::cell('Payment provider answered after 10 seconds', 'Comes and goes', 'neutral'), 'Error', '26', '5 weeks ago', '3 hours ago', '/checkout/payment', 'No link found'],
                        [self::cell('Image style could not be created', 'Unchanged', 'neutral'), 'Warning', '62', '4 months ago', '40 min ago', '/shop', 'No link found'],
                    ], 'Personal data, addresses and credentials are removed before anything is shown. Pilot groups repeats rather than raising each line.'),
                ],
                'saltmarsh' => ['6 minutes ago', self::stats([['Errors today', '4'], ['Usual day', '6'], ['New kinds of error', '0'], ['Warnings today', '18']]),
                    self::table('Errors, grouped', ['Error', 'Level', 'Times', 'First seen', 'Last seen', 'Where', 'After deployment'], [[self::cell('Email address was refused by the mail server', 'Unchanged', 'neutral'), 'Error', '4', '3 months ago', '2 hours ago', 'Queue: bid notifications', 'No link found']])],
            ],
            'performance' => [
                'saltmarsh' => ['6 minutes ago',
                    self::stats([['Availability, 30 days', '99.94%'], ['Response time', '412 ms'], ['Server errors', '0.2%'], ['Requests, last hour', '18,240']]),
                    self::chart('Response time, average', 'line', $hours, [['Today', [310, 295, 290, 340, 420, 455, 430, 418, 405, 440, 421, 412], 'ink'], ['The day before', [300, 290, 285, 330, 390, 410, 402, 396, 388, 401, 398, 390], 'grey']], 'Today is close to the day before.', ' ms'),
                    self::table('Resources', ['Service', 'CPU', 'Memory', 'Disk'], [['app', '61% of 2 cores', '71% of 4 GB', self::cell('84% of 50 GB', 'Fills in about 11 days', 'warning')], ['database', '38% of 2 cores', '64% of 8 GB', '41% of 80 GB'], ['solr', '22% of 1 core', '58% of 2 GB', '19% of 10 GB']]),
                    self::table('Slowest pages', ['Page', 'Slowest 4%', 'Requests'], [[self::cell('/lots', mono: true), '2,910 ms', '4,120'], [self::cell('/sale/next', mono: true), '1,240 ms', '960'], [self::cell('/lots/{lot}', mono: true), '880 ms', '9,305']]),
                    self::signals(['CPU, memory and disk' => 'Yes', 'Response times and errors' => 'Yes', 'Slowest pages' => 'Yes', 'Queues' => 'No, needs the connector']),
                ],
                'fernhill-shop' => ['8 minutes ago', self::stats([['Availability, 30 days', '99.98%'], ['Response time', '286 ms'], ['Server errors', '0.1%'], ['Requests, last hour', '6,810']]),
                    self::table('Resources', ['Service', 'CPU', 'Memory', 'Disk'], [['web', '34% of 2 cores', '52% of 4 GB', '37% of 40 GB'], ['database', '21% of 1 core', '49% of 4 GB', '22% of 20 GB']]),
                    self::signals(['CPU, memory and disk' => 'Yes', 'Response times and errors' => 'Yes', 'Slowest pages' => 'No', 'Queues' => 'No, needs the connector'])],
                'harbour-lane' => ['14 minutes ago', self::stats([['Availability, 30 days', '100%'], ['Response time', '94 ms'], ['Server errors', '0%'], ['Requests, last hour', '212']]),
                    self::signals(['CPU, memory and disk' => 'No', 'Response times and errors' => 'From website checks', 'Slowest pages' => 'No', 'Queues' => 'No'])],
            ],
            'seo' => [
                'fernhill-shop' => ['3 hours ago',
                    self::stats([['Pages checked', '486'], ['Limit', '500'], ['Pages with a problem', '231'], ['Changed since yesterday', '4']]),
                    self::table('Technical checks', ['Check', 'Result', 'Pages'], [
                        ['Canonical addresses', self::cell('Point at another site', 'Fix merged, waiting to be checked', 'warning'), '212'], ['Pages kept out of search', self::cell('As expected', tone: 'success'), '0'], ['Broken internal links', self::cell('None found', tone: 'success'), '0'],
                        ['Redirect chains and loops', self::cell('3 chains', 'Longest is 4 steps', 'warning'), '3'], ['Missing or repeated titles', self::cell('Repeated', tone: 'warning'), '6'], ['Missing or repeated descriptions', self::cell('Missing', tone: 'warning'), '10'],
                        ['Structured data', self::cell('Valid', tone: 'success'), '0'], ['Sitemap', self::cell('Up to date, 481 addresses', tone: 'success'), '0'], ['robots.txt', self::cell('Unchanged for 41 days', tone: 'success'), '0'],
                    ], 'The crawl skips /checkout, /user and addresses with a query. Change this in the settings.'),
                    self::empty('Search performance', 'Google Search Console isn\'t connected', 'Impressions, clicks and indexing come from Google, not from the checks above. Connect it to see them here.'),
                ],
                'fernhill-trade' => ['3 hours ago', self::stats([['Pages checked', '64'], ['Limit', '500'], ['Pages with a problem', '2'], ['Changed since yesterday', '0']]),
                    self::table('Technical checks', ['Check', 'Result', 'Pages'], [['Broken internal links', self::cell('9 broken links', tone: 'warning'), '2'], ['Canonical addresses', self::cell('Correct', tone: 'success'), '0'], ['robots.txt', self::cell('Changed 4 days ago', 'Dismissed as expected', 'neutral'), '0'], ['Sitemap', self::cell('Up to date', tone: 'success'), '0']])],
                'harbour-lane' => ['3 hours ago', self::stats([['Pages checked', '18'], ['Limit', '500'], ['Pages with a problem', '0'], ['Changed since yesterday', '0']]),
                    self::table('Technical checks', ['Check', 'Result', 'Pages'], [['Broken internal links', self::cell('None found', tone: 'success'), '0'], ['Titles and descriptions', self::cell('Every page has its own', tone: 'success'), '0'], ['Canonical addresses', self::cell('Correct', tone: 'success'), '0'], ['Sitemap', self::cell('Up to date', tone: 'success'), '0']]),
                    self::chart('Google Search clicks', 'line', $weeks, [['Clicks', [184, 192, 178, 201, 210, 205, 214, 219], 'ink']], 'Clicks have risen slowly over eight weeks. From Google Search Console.')],
                'westbrook' => ['4 hours ago', self::stats([['Pages checked', '12'], ['Limit', '500'], ['Pages with a problem', '2'], ['Changed since yesterday', '0']]),
                    self::table('Technical checks', ['Check', 'Result', 'Pages'], [['Missing or repeated titles', self::cell('Repeated', tone: 'warning'), '2'], ['Broken internal links', self::cell('None found', tone: 'success'), '0']])],
            ],
            'privacy' => [
                'fernhill-shop' => ['3 hours ago',
                    self::stats([['Cookies found', '9'], ['Set before consent', '4'], ['New this week', '1'], ['Third-party domains', '5']]),
                    self::table('Before and after consent', ['Step', 'What a visitor should get', 'What happened'], [
                        ['Before choosing', 'Only necessary cookies', self::cell('A marketing cookie was set', tone: 'danger')], ['After Reject', 'Only necessary cookies', self::cell('The marketing cookie stayed', tone: 'danger')], ['After Accept', 'Every category', self::cell('As expected', tone: 'success')], ['Changing your mind', 'The banner opens again', self::cell('As expected', tone: 'success')],
                    ]),
                    self::table('Cookies', ['Cookie', 'Category', 'Set by', 'Before consent', 'First seen'], [
                        [self::cell('_adtrail_id', 'New', 'danger', true), 'Marketing', 'cdn.adtrail.example', 'Set', '2 days ago'], [self::cell('SSESS…', mono: true), 'Necessary', 'This site', 'Set', '14 months ago'], [self::cell('commerce_cart', mono: true), 'Necessary', 'This site', 'Set', '14 months ago'],
                        [self::cell('consent', mono: true), 'Necessary', 'This site', 'Set', '14 months ago'], [self::cell('_stats', mono: true), 'Analytics', 'stats.example', 'Not set', '8 months ago'],
                    ]),
                    self::table('Other checks', ['Check', 'Result'], [['Third-party domains since the last deployment', self::cell('1 new: cdn.adtrail.example', tone: 'warning')], ['Privacy policy page', self::cell('Unchanged for 63 days', tone: 'success')], ['Personal data in page addresses', self::cell('None found on the pages checked', tone: 'success')]]),
                ],
                'harbour-lane' => ['3 hours ago', self::stats([['Cookies found', '1'], ['Set before consent', '1'], ['New this week', '0'], ['Third-party domains', '0']]),
                    self::table('Cookies', ['Cookie', 'Category', 'Set by', 'Before consent', 'First seen'], [[self::cell('consent', mono: true), 'Necessary', 'This site', 'Set', '6 months ago']])],
            ],
            'search' => [
                'saltmarsh' => ['25 minutes ago',
                    self::stats([['Searches today', '2,310'], ['Found nothing', '14%'], ['Errors', '0.3%'], ['Average time', '180 ms']]),
                    self::chart('Lots waiting to be indexed', 'line', $hours, [['Waiting', [0, 0, 0, 0, 0, 0, 64, 131, 190, 262, 330, 386], 'ink']], 'The index stopped accepting new lots 16 hours ago.'),
                    self::table('Service', ['Part', 'State', 'Detail'], [['Solr', self::cell('Answering', tone: 'success'), '99.9% this week'], ['Index: lots', self::cell('Failing', tone: 'danger'), 'Last complete 16 hours ago'], ['Index: articles', self::cell('Up to date', tone: 'success'), 'Last complete 20 minutes ago']]),
                    self::table('Expected results', ['Search', 'Should find', 'Result'], [['longcase clock', 'Lot 2207 in the first 5', self::cell('Not found', tone: 'danger')], ['silver teapot', 'Lot 1984 in the first 5', self::cell('Found, 2nd', tone: 'success')], ['how to bid', 'The bidding guide first', self::cell('Found, 1st', tone: 'success')]], 'Searches that matter, checked after every index.'),
                    self::table('Searches that found nothing', ['Search', 'Times this week', 'Before'], [['longcase clock', '41', '0'], ['georgian mirror', '33', '2'], ['jewelery', '19', '21']]),
                ],
                'fernhill-shop' => ['8 minutes ago', self::stats([['Searches today', '640'], ['Found nothing', '6%'], ['Errors', '0%'], ['Average time', '210 ms']]),
                    self::table('Service', ['Part', 'State', 'Detail'], [['Search API with the database', self::cell('Answering', tone: 'success'), '100% this week'], ['Index: products', self::cell('Up to date', tone: 'success'), 'Last complete 8 minutes ago']]),
                    self::table('Expected results', ['Search', 'Should find', 'Result'], [['mug', 'Stoneware mug in the first 3', self::cell('Found, 1st', tone: 'success')], ['gift card', 'Gift cards first', self::cell('Found, 1st', tone: 'success')]])],
            ],
            'accessibility' => [
                'saltmarsh' => ['1 day ago',
                    self::stats([['Pages checked', '40'], ['Problems', '86'], ['Pages affected', '31'], ['New this week', '64']]),
                    self::table('Problems a tool can detect', ['Problem', 'Rule', 'Places', 'Example'], [
                        [self::cell('Images without a text alternative', 'Serious', 'warning'), 'WCAG 1.1.1', '64', self::cell('/lots/2207', mono: true)], [self::cell('Text too faint against its background', 'Serious', 'warning'), 'WCAG 1.4.3', '14', self::cell('/sale/next', mono: true)],
                        [self::cell('Form fields without a label', 'Critical', 'danger'), 'WCAG 3.3.2', '2', self::cell('/register-to-bid', mono: true)], [self::cell('Headings that skip a level', 'Moderate', 'neutral'), 'Good practice', '6', self::cell('/about', mono: true)],
                    ]),
                    self::callout('neutral', 'What a tool can\'t tell you', 'Keyboard order, whether labels make sense and how the page reads aloud all need a person. Plan a manual check before relying on this.'),
                ],
                'harbour-lane' => ['4 days ago', self::stats([['Pages checked', '18'], ['Problems', '0'], ['Pages affected', '0'], ['New this week', '0']]),
                    self::callout('neutral', 'No problems a tool can detect', 'This isn\'t proof that the site meets WCAG. People still need to test it, with a keyboard and a screen reader.')],
            ],
            'revenue' => [
                'fernhill-shop' => ['22 minutes ago',
                    self::stats([['Revenue yesterday', '£1,940', '34%', 'down', false], ['Orders', '41', '32%', 'down', false], ['Conversion', '1.3%', '0.6 points', 'down', false], ['Average order', '£47', '4%', 'down', false]]),
                    self::chart('Revenue a day', 'line', $days, [['This period', [2900, 3010, 2870, 2940, 3120, 2980, 3050, 2890, 2960, 2910, 2010, 1940], 'ink'], ['Four weeks earlier', [2810, 2950, 2900, 2880, 3040, 2990, 3010, 2860, 2930, 2870, 2940, 2950], 'grey']], 'Revenue fell two days ago, on the day of a deployment, and hasn\'t recovered.', '£'),
                    self::table('Checkout', ['Measure', 'Yesterday', 'Usual'], [['Payments refused', '3.1%', '2.9%'], ['Checkout errors', self::cell('6.4%', tone: 'danger'), '0.4%'], ['Baskets left behind', self::cell('78%', tone: 'warning'), '66%']]),
                    self::callout('neutral', 'How this is compared', 'Pounds sterling, Europe/London days, against the same weekdays over the four weeks before. A change after a deployment is a clue, not proof of the cause.'),
                ],
            ],
            'customer-service' => [
                'fernhill-shop' => ['5 hours ago',
                    self::stats([['Requests this week', '58', '49%', 'up', false], ['Usual week', '39'], ['About the website', '26'], ['Waiting over a day', '4']]),
                    self::chart('Requests a week', 'bar', $weeks, [['About something else', [31, 34, 30, 33, 32, 35, 31, 32], 'grey'], ['About the website', [6, 7, 5, 8, 6, 7, 8, 26], 'ink']], 'Requests about the website tripled this week.'),
                    self::table('What people report', ['Theme', 'This week', 'Usual', 'Possible link'], [['Gift card balance', self::cell('17', tone: 'warning'), '2', 'Deployment a41c7de'], ['Can\'t pay', '5', '3', 'No link found'], ['Delivery times', '14', '13', 'No link found']], 'Themes and totals only. Pilot doesn\'t keep conversations, names or contact details.'),
                ],
            ],
            'behaviour' => [
                'fernhill-shop' => ['1 day ago',
                    self::stats([['Visits this week', '22,400'], ['Reach the basket', '9.1%'], ['Finish checkout', '1.3%'], ['Biggest drop', 'Delivery']]),
                    self::table('Checkout, step by step', ['Step', 'Phones', 'Computers', 'Week before, phones'], [['Basket', '100%', '100%', '100%'], ['Your details', '81%', '86%', '82%'], ['Delivery', self::cell('44%', 'Biggest drop', 'warning'), '61%', '52%'], ['Payment', '38%', '55%', '46%'], ['Order placed', '31%', '49%', '40%']], 'Share of people who reach each step. Groups under 50 people are left out.'),
                    self::table('Journeys worth testing', ['Journey', 'Why', 'Covered by a test'], [['Checkout on a phone', 'Largest drop, and it changed this week', self::cell('Not yet', tone: 'warning')], ['Search for a product', 'Starts 38% of orders', self::cell('Yes', tone: 'success')]]),
                ],
            ],
            'catalogue' => [
                'saltmarsh' => ['15 hours ago',
                    self::stats([['Lots checked', '6,204'], ['With a problem', '151'], ['Rules', '6'], ['Last import', '337 of 410']]),
                    self::table('Rules', ['Rule', 'Set by', 'Failing'], [['Every estimate needs a currency', 'Your team', self::cell('73', tone: 'danger')], ['Every lot has a photograph', 'Pilot', self::cell('12', tone: 'warning')], ['Every lot has a description', 'Pilot', self::cell('66', tone: 'warning')], ['The low estimate is below the high one', 'Your team', self::cell('0', tone: 'success')], ['Lots in a published sale are published', 'Your team', self::cell('0', tone: 'success')], ['Lot numbers aren\'t repeated in a sale', 'Your team', self::cell('0', tone: 'success')]], 'Rules describe your own content, so they suit a shop, an auction or a library equally.'),
                    self::table('Imports', ['When', 'From', 'Result'], [['Last night', 'Consignor lots', self::cell('73 rejected', tone: 'danger')], ['The night before', 'Consignor lots', self::cell('Worked, 388 lots', tone: 'success')]]),
                ],
                'fernhill-shop' => ['4 hours ago', self::stats([['Products checked', '412'], ['With a problem', '0'], ['Rules', '4'], ['Last stock sync', 'Worked']]),
                    self::table('Rules', ['Rule', 'Set by', 'Failing'], [['Every product has a price above £0', 'Pilot', self::cell('0', tone: 'success')], ['Every product has a photograph', 'Pilot', self::cell('0', tone: 'success')], ['Every product has a description', 'Pilot', self::cell('0', tone: 'success')], ['Products in stock are published', 'Your team', self::cell('0', tone: 'success')]])],
            ],
        ];
    }

    private static function stats(array $items): array
    {
        return ['type' => 'stats', 'items' => array_map(fn (array $item) => array_filter(['label' => $item[0], 'value' => $item[1], 'delta' => $item[2] ?? null, 'trend' => $item[3] ?? null, 'good' => $item[4] ?? null], fn ($value) => $value !== null), $items)];
    }

    private static function chart(string $title, string $kind, array $labels, array $series, string $says, string $unit = ''): array
    {
        return ['type' => 'chart', 'title' => $title, 'kind' => $kind, 'labels' => $labels, 'series' => array_map(fn (array $each) => ['label' => $each[0], 'values' => $each[1], 'tone' => $each[2]], $series), 'says' => $says, 'unit' => $unit];
    }

    private static function table(string $title, array $columns, array $rows, ?string $note = null): array
    {
        return ['type' => 'table', 'title' => $title, 'columns' => $columns, 'rows' => $rows, 'note' => $note];
    }

    private static function cronTable(array $rows): array
    {
        return self::table('Scheduled jobs', ['Job', 'State', 'Last worked', 'Last tried', 'Next due', 'Took'], $rows, 'A job counts as late 15 minutes after it was due. Change this in the settings.');
    }

    private static function signals(array $signals): array
    {
        return self::table('What this host reports', ['Figure', 'Available'], array_map(null, array_keys($signals), array_values($signals)));
    }

    private static function callout(string $tone, string $title, string $text): array
    {
        return ['type' => 'callout', 'tone' => $tone, 'title' => $title, 'text' => $text];
    }

    private static function empty(string $title, string $heading, string $text): array
    {
        return ['type' => 'empty', 'title' => $title, 'heading' => $heading, 'text' => $text];
    }

    private static function cell(string $text, ?string $sub = null, ?string $tone = null, bool $mono = false): array
    {
        return ['text' => $text, 'sub' => $sub, 'tone' => $tone, 'mono' => $mono];
    }
}
