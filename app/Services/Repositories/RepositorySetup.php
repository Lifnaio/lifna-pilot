<?php

namespace App\Services\Repositories;

use App\Models\ProjectRepository;
use App\Services\Hosting\HostingProviders;
use App\Services\Logs\LogProviders;
use App\Services\Workflows\WorkflowService;

/**
 * What a repository's settings come to: the value in force, and whether it is the repository's own or a default it follows.
 */
class RepositorySetup
{
    /** Settings a repository can hand back, so it follows the default again. */
    public const RESTORABLE = ['base_branch', 'branch_pattern', 'pr_title_format', 'workflow_id'];

    public function __construct(
        private readonly WorkflowService $workflows,
        private readonly HostingProviders $hosting,
        private readonly LogProviders $logs,
    ) {}

    /**
     * Set on the repository's own settings page.
     *
     * @return array<string, array{label: string, value: string, own: bool, source: string, mono: bool}> by column
     */
    public function own(ProjectRepository $repository): array
    {
        $fact = fn (string $label, ?string $own, string $default, string $source, bool $mono = true) => [
            'label' => $label, 'value' => $own ?? $default, 'own' => $own !== null, 'source' => $own !== null ? 'Own setting' : $source, 'mono' => $mono,
        ];

        return [
            'base_branch' => $fact('Base branch', $repository->base_branch ?: null, (string) $repository->default_branch, 'The repository\'s default branch'),
            'workflow_id' => $fact('Workflow', $repository->workflow?->name, $this->workflows->defaultFor($repository->project->organisation)->name, 'Team default', false),
            'branch_pattern' => $fact('Branch names', $repository->branch_pattern ?: null, BranchNamer::DEFAULT_BRANCH_PATTERN, 'Pilot\'s default'),
            'pr_title_format' => $fact('Pull request titles', $repository->pr_title_format ?: null, BranchNamer::DEFAULT_TITLE_FORMAT, 'Pilot\'s default'),
        ];
    }

    /**
     * Set for each repository under Repository defaults, where the team's connections are. Null means not set up.
     *
     * @return array<string, array{label: string, value: ?string, source: ?string, section: string}>
     */
    public function shared(ProjectRepository $repository): array
    {
        $project = $repository->project;
        $jira = $project->organisation->hasJiraSite();
        $sentHere = $project->jiraLinks->where('default_repository_id', $repository->id)->pluck('jira_project_key');
        $labels = $repository->jiraLabels();
        $issues = $repository->issueLabels();

        return [
            'jira' => ['label' => 'Jira tickets', 'section' => 'jira', ...match (true) {
                ! $jira => ['value' => null, 'source' => null],
                $sentHere->isNotEmpty() || $labels !== [] => [
                    'value' => collect([$sentHere->join(', '), $labels === [] ? null : 'labelled '.implode(', ', $labels)])->filter()->join(' · '),
                    'source' => 'Own setting',
                ],
                $repository->jira_default => ['value' => 'Tickets with no other rule', 'source' => 'Team default'],
                default => ['value' => 'When someone chooses it', 'source' => 'No rule sends tickets here'],
            }],
            'issues' => ['label' => $repository->providerName().' issues', 'section' => 'tickets',
                'value' => $repository->show_issues ? ($issues === [] ? 'Offered for pick-up' : 'Labelled '.implode(', ', $issues)) : 'Turned off', 'source' => null],
            'previews' => ['label' => 'Previews', 'section' => 'hosting',
                'value' => $repository->hosting_site_id === null ? null : ($repository->hosting_site_name ?: $repository->hosting_site_id),
                'source' => $repository->hosting_site_id === null ? null : ($this->hosting->find($repository->hosting_provider)?->name() ?? $repository->hosting_provider)],
            'watch' => ['label' => 'Live site checks', 'section' => 'site-watch', 'value' => $repository->watch_site ? 'Every 15 minutes' : null, 'source' => null],
            'logs' => ['label' => 'Error logs', 'section' => 'logs',
                'value' => $repository->log_provider === null ? null : ($this->logs->find($repository->log_provider)?->name() ?? $repository->log_provider), 'source' => null],
        ];
    }
}
