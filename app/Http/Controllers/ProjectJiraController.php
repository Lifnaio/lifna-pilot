<?php

namespace App\Http\Controllers;

use App\Models\JiraProjectLink;
use App\Models\Project;
use App\Services\Jira\JiraProjectLinks;
use App\Services\Tasks\JiraIssueImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProjectJiraController extends Controller
{
    public function __construct(private readonly JiraProjectLinks $links) {}

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);
        abort_unless($project->organisation->hasJiraSite(), 404);

        // Fields are keyed by project id so the same partial can serve any page that lists projects.
        $id = $project->id;
        $data = $request->validate([
            "links.{$id}" => ['required', 'array', 'max:'.(JiraProjectLinks::MAX_LINKS + 1)],
            "links.{$id}.*.key" => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z][A-Za-z0-9_]{0,49}$/'],
            "links.{$id}.*.purpose" => ['nullable', Rule::in(array_keys(JiraProjectLink::PURPOSES))],
            "links.{$id}.*.pickup" => ['sometimes', 'boolean'],
            "links.{$id}.*.overnight" => ['sometimes', 'boolean'],
            "links.{$id}.*.remove" => ['sometimes', 'boolean'],
            "links.{$id}.*.repository" => ['nullable', 'integer'],
            "links.{$id}.*.filter_label" => ['nullable', 'string', 'max:100', 'regex:'.JiraIssueImporter::LABEL_PATTERN],
            "links.{$id}.*.hidden_statuses" => ['sometimes', 'array', 'max:'.JiraProjectLink::MAX_HIDDEN_STATUSES],
            "links.{$id}.*.hidden_statuses.*" => ['string', 'regex:'.JiraIssueImporter::STATUS_NUMBER_PATTERN],
            "links.{$id}.*.trigger" => ['nullable', Rule::in(JiraProjectLink::TRIGGERS)],
            "links.{$id}.*.pickup_statuses" => ['sometimes', 'array', 'max:'.JiraProjectLink::MAX_HIDDEN_STATUSES],
            "links.{$id}.*.pickup_statuses.*" => ['string', 'regex:'.JiraIssueImporter::STATUS_NUMBER_PATTERN],
            "links.{$id}.*.moves" => ['sometimes', 'array:'.implode(',', JiraProjectLink::MOVE_STAGES)],
            "links.{$id}.*.moves.*" => ['nullable', 'string', 'regex:'.JiraIssueImporter::STATUS_NUMBER_PATTERN],
            "links.{$id}.*.comment_on_pr" => ['sometimes', 'boolean'],
            "links.{$id}.*.comment_on_plan" => ['sometimes', 'boolean'],
            "links.{$id}.*.comment_test_steps" => ['sometimes', 'boolean'],
            "links.{$id}.*.plan_ahead" => ['sometimes', 'boolean'],
            "links.{$id}.*.plan_ahead_per_night" => ['sometimes', 'integer', 'min:1', 'max:'.JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT],
            "links.{$id}.*.plan_ahead_comment" => ['sometimes', 'boolean'],
            "routes.{$id}" => ['sometimes', 'array', 'max:100'],
            "routes.{$id}.*" => ['nullable', 'string', 'max:1000', 'regex:/^[A-Za-z0-9_.,\s-]*$/'],
            "default_repository.{$id}" => ['sometimes', 'nullable', 'integer'],
        ], [
            "routes.{$id}.*.regex" => 'Labels are letters, numbers, dots, dashes and underscores, separated by commas.',
            "links.{$id}.*.key.regex" => 'A Jira project key is letters and numbers, like SHOP.',
            "links.{$id}.*.filter_label.regex" => 'A Jira label is letters, numbers, dots, dashes and underscores.',
        ]);

        $this->links->sync($project, $request->user(), array_map(fn (array $link) => [
            'key' => empty($link['remove']) ? (string) ($link['key'] ?? '') : '',
            'purpose' => $link['purpose'] ?? null,
            'pickup' => (bool) ($link['pickup'] ?? false),
            'overnight' => (bool) ($link['overnight'] ?? false),
            'repository' => isset($link['repository']) ? (int) $link['repository'] : null,
            'filter_label' => (string) ($link['filter_label'] ?? ''),
            'hidden_statuses' => array_values($link['hidden_statuses'] ?? []),
            'trigger' => $link['trigger'] ?? null,
            'pickup_statuses' => array_values($link['pickup_statuses'] ?? []),
            'moves' => $link['moves'] ?? [],
            'comment_on_pr' => (bool) ($link['comment_on_pr'] ?? false),
            'comment_on_plan' => (bool) ($link['comment_on_plan'] ?? false),
            'comment_test_steps' => (bool) ($link['comment_test_steps'] ?? false),
            'plan_ahead' => (bool) ($link['plan_ahead'] ?? false),
            'plan_ahead_per_night' => (int) ($link['plan_ahead_per_night'] ?? 10),
            'plan_ahead_comment' => (bool) ($link['plan_ahead_comment'] ?? false),
        ], array_values($data['links'][$id])));

        if (isset($data['routes'][$id]) || isset($data['default_repository'][$id])) {
            $this->links->syncRoutes($project, $request->user(), array_map(fn ($labels) => (string) $labels, $data['routes'][$id] ?? []), isset($data['default_repository'][$id]) ? (int) $data['default_repository'][$id] : null);
        }

        return redirect()->to(route('projects.settings', $project).'#jira')->with('status', 'Jira settings saved.');
    }
}
