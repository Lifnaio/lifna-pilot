<?php

namespace App\Services\Monitoring;

use App\Enums\MonitoringCategory;

/**
 * Everything Pilot is designed to check, in one list, so navigation, settings and coverage can't disagree. `built` says
 * whether this version really collects it; the rest are shown as planned outside a demonstration.
 */
final class Capabilities
{
    public const MODES = [
        'monitor' => ['Monitor only', 'Record findings. A person decides what happens next.'],
        'investigate' => ['Investigate', 'Also let Pilot look into the cause of new findings and write up what it found.'],
        'tasks' => ['Create tasks', 'Also start a task for each new finding. Its plan still waits for approval.'],
        'fixes' => ['Prepare fixes', 'Also carry on through the approved workflow to a draft pull request. A person approves the plan and merges.'],
    ];

    public const FREQUENCIES = ['15m' => 'Every 15 minutes', '1h' => 'Every hour', '6h' => 'Every 6 hours', '1d' => 'Every day', '7d' => 'Every week'];

    public const SENSITIVITIES = ['low' => 'Low: only clear problems', 'normal' => 'Normal', 'high' => 'High: small changes too'];

    public const NOTIFY = ['urgent' => 'Critical and high findings', 'all' => 'Every new finding', 'digest' => 'One daily summary', 'none' => 'Nothing'];

    /** @return array<string, array{category: MonitoringCategory, label: string, description: string, sources: list<string>, frequency: string, usage: string, built: bool, note?: string}> */
    public static function all(): array
    {
        $security = MonitoringCategory::Security;
        $operations = MonitoringCategory::Operations;
        $website = MonitoringCategory::Website;
        $business = MonitoringCategory::Business;
        $none = 'No AI. A few API requests a check';

        return [
            'dependencies' => ['category' => $security, 'label' => 'Vulnerable packages', 'description' => 'Known vulnerabilities in Composer, npm and Drupal packages.', 'sources' => ['GitHub Dependabot alerts', 'Drupal security advisories'], 'frequency' => '1d', 'usage' => $none, 'built' => true,
                'note' => 'No reported vulnerability doesn\'t prove a package is secure. It means none has been published for the versions in use.'],
            'secrets' => ['category' => $security, 'label' => 'Exposed credentials', 'description' => 'Keys, tokens and passwords that look as if they were committed.', 'sources' => ['Repository files'], 'frequency' => '1d', 'usage' => $none, 'built' => false],
            'headers' => ['category' => $security, 'label' => 'Site security settings', 'description' => 'HTTPS certificate, security headers and cookie flags.', 'sources' => ['The public website'], 'frequency' => '1d', 'usage' => 'No AI. One page request a check', 'built' => false],
            'access' => ['category' => $security, 'label' => 'Unusual activity', 'description' => 'Bursts of failed sign-ins and other unusual patterns, counted without storing who.', 'sources' => ['Application logs'], 'frequency' => '15m', 'usage' => $none, 'built' => false],

            'queues' => ['category' => $operations, 'label' => 'Queues', 'description' => 'Waiting, running and failed jobs, and whether workers keep up.', 'sources' => ['Drupal queues', 'Laravel queues', 'Symfony Messenger'], 'frequency' => '15m', 'usage' => $none, 'built' => false,
                'note' => 'Needs a small connector in the application, because hosting platforms don\'t report queues.'],
            'cron' => ['category' => $operations, 'label' => 'Scheduled jobs', 'description' => 'Whether each job really ran, how long it took and whether it worked.', 'sources' => ['Drupal cron', 'Laravel scheduler', 'Hosting cron log'], 'frequency' => '15m', 'usage' => $none, 'built' => false,
                'note' => 'A schedule on its own is never counted as a run. Pilot needs a report from the job itself.'],
            'logs' => ['category' => $operations, 'label' => 'Error logs', 'description' => 'New and recurring errors, grouped, with personal data and credentials removed.', 'sources' => ['Logz.io', 'Hosting logs'], 'frequency' => '15m', 'usage' => 'No AI until someone investigates', 'built' => false],
            'performance' => ['category' => $operations, 'label' => 'Performance and availability', 'description' => 'CPU, memory, disk, response times and server errors against the day before.', 'sources' => ['Upsun'], 'frequency' => '15m', 'usage' => $none, 'built' => true,
                'note' => 'Upsun reports every figure here. Lifna Cloud and Vallic Cloud don\'t report them to Pilot yet.'],

            'seo' => ['category' => $website, 'label' => 'SEO', 'description' => 'Links, titles, canonical addresses, indexing rules and the sitemap.', 'sources' => ['The public website', 'Google Search Console'], 'frequency' => '1d', 'usage' => 'No AI. Up to 500 pages a crawl', 'built' => false],
            'privacy' => ['category' => $website, 'label' => 'Privacy and cookies', 'description' => 'Cookies, third-party scripts and what happens before and after consent.', 'sources' => ['The public website in a test browser'], 'frequency' => '1d', 'usage' => 'No AI. About 2 browser minutes a check', 'built' => false,
                'note' => 'These are possible issues for a person to review. Pilot can\'t certify that a site complies with GDPR or any other law.'],
            'search' => ['category' => $website, 'label' => 'Site search', 'description' => 'Whether search answers, stays up to date and finds what people look for.', 'sources' => ['Drupal Search API', 'Solr', 'Elasticsearch', 'OpenSearch', 'Meilisearch'], 'frequency' => '1h', 'usage' => $none, 'built' => false],
            'accessibility' => ['category' => $website, 'label' => 'Accessibility', 'description' => 'Problems a tool can detect, with the pages they are on.', 'sources' => ['The public website in a test browser'], 'frequency' => '7d', 'usage' => 'No AI. About 4 browser minutes a check', 'built' => false,
                'note' => 'Automated checks find only some accessibility problems. Passing them doesn\'t show that a site meets WCAG; people still need to test it.'],

            'revenue' => ['category' => $business, 'label' => 'Revenue', 'description' => 'Orders, revenue and payment failures, against a comparable period.', 'sources' => ['Drupal Commerce', 'Analytics', 'Custom metrics'], 'frequency' => '1h', 'usage' => $none, 'built' => false],
            'customer-service' => ['category' => $business, 'label' => 'Customer service', 'description' => 'How much support people need and what they report. Totals and themes, never whole conversations.', 'sources' => ['Help desk'], 'frequency' => '1d', 'usage' => 'A small model groups themes: about £0.02 a day', 'built' => false],
            'behaviour' => ['category' => $business, 'label' => 'User behaviour', 'description' => 'Where people drop out of important journeys. Totals only, never one person.', 'sources' => ['Analytics'], 'frequency' => '1d', 'usage' => $none, 'built' => false],
            'catalogue' => ['category' => $business, 'label' => 'Catalogue', 'description' => 'Missing, wrong or out-of-date items, and imports that fail.', 'sources' => ['Drupal', 'Custom rules'], 'frequency' => '6h', 'usage' => $none, 'built' => false],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $key): ?array
    {
        return $key === 'regressions' ? ['category' => MonitoringCategory::Testing, 'label' => 'Regression', 'built' => false] : (self::all()[$key] ?? null);
    }

    /** @return array<string, array<string, mixed>> */
    public static function in(MonitoringCategory $category): array
    {
        return array_filter(self::all(), fn (array $capability) => $capability['category'] === $category);
    }
}
