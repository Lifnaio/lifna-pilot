<?php

namespace App\Services\Support;

use Illuminate\Support\Str;

/** The how-to guides on the Help page, in reading order. Each slug has a view at help/guides/{slug}. */
class HelpGuides
{
    private const GROUPS = [
        'Start here' => [
            'getting-started' => ['title' => 'Get started', 'summary' => 'Teams, roles, repositories and your first task'],
            'task-states' => ['title' => 'What a task\'s status means', 'summary' => 'The four states, and who acts next'],
        ],
        'Working on a task' => [
            'pick-up-tickets' => ['title' => 'Pick up tickets', 'summary' => 'Turn a Jira ticket or GitHub issue into a task, or write one yourself'],
            'questions-and-plans' => ['title' => 'Answer questions and approve plans', 'summary' => 'What the plan covers, who can approve, and when it needs a fresh approval'],
            'pull-requests' => ['title' => 'Pull requests and follow-ups', 'summary' => 'Reviews, failed checks, automatic fixes and merge conflicts'],
            'testing' => ['title' => 'Testing a change', 'summary' => 'Ask someone to test the preview, and record a pass or fail'],
            'previews' => ['title' => 'Preview sites', 'summary' => 'Lifna Cloud, Upsun and Vallic Cloud previews and deploy logs'],
            'radar' => ['title' => 'Radar: security alerts', 'summary' => 'See vulnerable packages across your repositories and start the updates'],
        ],
        'Connecting services' => [
            'github' => ['title' => 'Link GitHub', 'summary' => 'Install the app, choose repositories, and link your own account'],
            'jira' => ['title' => 'Link Jira', 'summary' => 'Connect a site, pick up tickets, and handle suggested ticket updates'],
            'figma' => ['title' => 'Use Figma designs', 'summary' => 'Connect your account, add a frame to a task, and what happens when it changes'],
        ],
        'Costs' => [
            'ai-spend' => ['title' => 'AI spend and budgets', 'summary' => 'What a task costs, the spend report, budgets and planning overnight'],
        ],
    ];

    /** @return array<string, array{title: string, summary: string}> */
    public function all(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    /** @return array{title: string, summary: string}|null */
    public function find(string $slug): ?array
    {
        return $this->all()[$slug] ?? null;
    }

    /**
     * The guides under their headings, only those that mention every word searched for, in the title or anywhere in the text.
     *
     * @return array<string, array<string, array{title: string, summary: string}>>
     */
    public function search(string $query): array
    {
        $words = preg_split('/\s+/', Str::lower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return self::GROUPS;
        }

        $matches = fn (array $guide, string $slug) => Str::containsAll(
            Str::lower($guide['title'].' '.$guide['summary'].' '.html_entity_decode(strip_tags($this->html($slug)), ENT_QUOTES)), $words);

        return array_filter(array_map(fn (array $guides) => array_filter($guides, $matches, ARRAY_FILTER_USE_BOTH), self::GROUPS));
    }

    /**
     * A guide's text with its headings made linkable, and those headings for the "On this page" list.
     *
     * @return array{html: string, sections: array<string, string>}
     */
    public function page(string $slug): array
    {
        $sections = [];
        $html = preg_replace_callback('#<h2>(.*?)</h2>#s', function (array $heading) use (&$sections) {
            $title = html_entity_decode(strip_tags($heading[1]), ENT_QUOTES);
            $id = 'section-'.Str::slug($title);
            $sections[$id] = $title;

            return '<h2 id="'.$id.'">'.$heading[1].'</h2>';
        }, $this->html($slug));

        return ['html' => $html, 'sections' => $sections];
    }

    /** @return array{previous: ?string, next: ?string} the slugs either side, in the order the Help page lists them */
    public function around(string $slug): array
    {
        $slugs = array_keys($this->all());
        $at = array_search($slug, $slugs, true);

        return ['previous' => $slugs[$at - 1] ?? null, 'next' => $slugs[$at + 1] ?? null];
    }

    private function html(string $slug): string
    {
        return view('help.guides.'.$slug)->render();
    }
}
