<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\GitHub\GitHubApp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the checks on the latest commit of the task's open pull request, with each failure's
 * annotations and the end of its log, so the agent works from the CI output rather than a guess.
 * Read-only, and only Pilot's own pull request. Logs are written by repository code, so the agent
 * is told to treat them as information.
 */
class PullRequestChecks
{
    public const TOOL = 'read_checks';

    public const FAILED_CONCLUSIONS = ['failure', 'timed_out', 'startup_failure'];

    private const MAX_LOG_CHARS = 6000;

    private const MAX_FAILED_CHECKS = 5;

    private Task $task;

    private bool $read = false;

    public function __construct(private readonly GitHubApp $github) {}

    /** Starts a fresh reply, or returns null when the task has no open GitHub pull request. */
    public function start(Task $task): ?static
    {
        if (! $task->hasOpenPullRequest() || ! $task->repository?->installation || $task->repository->isGitLab() || ! $this->github->isConfigured()) {
            return null;
        }

        $this->task = $task;
        $this->read = false;

        return $this;
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => self::TOOL,
            'description' => 'Read the CI checks on the latest commit of this task\'s open pull request: each check\'s result and, for failed ones, their annotations and the end of the log. Use it whenever checks fail or the team mentions CI, before working out the cause. Takes no input.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
        ];
    }

    /** @return array{content: string, error: bool} */
    public function run(): array
    {
        $this->read = true;
        $repository = $this->task->repository;
        $installationId = (int) $repository->installation->installation_id;
        $number = (int) $this->task->pull_request_number;

        try {
            $sha = $this->github->pullRequest($installationId, $repository->full_name, $number)['head_sha'] ?? null;
            $runs = $sha ? collect($this->github->checkRuns($installationId, $repository->full_name, $sha)) : null;
        } catch (RequestException $e) {
            return $e->response->status() === 403
                ? ['content' => 'Pilot\'s GitHub App isn\'t allowed to read checks on this repository. Ask the team to paste the failure, or to give the App read access to Checks and Actions.', 'error' => true]
                : ['content' => "Pilot couldn't read the checks on pull request #{$number} from GitHub just now.", 'error' => true];
        } catch (Throwable) {
            return ['content' => "Pilot couldn't read the checks on pull request #{$number} from GitHub just now.", 'error' => true];
        }

        if ($runs === null) {
            return ['content' => "Pilot couldn't find pull request #{$number} on GitHub.", 'error' => true];
        }

        if ($runs->isEmpty()) {
            return ['content' => 'No checks have reported on the latest commit (`'.substr($sha, 0, 7)."`) of pull request #{$number}.", 'error' => false];
        }

        $content = 'Checks on the latest commit (`'.substr($sha, 0, 7)."`) of pull request #{$number}:\n"
            .$runs->map(fn ($run) => "- {$run['name']}: ".($run['status'] === 'completed' ? ($run['conclusion'] ?? 'finished') : 'still running'))->implode("\n");

        foreach ($runs->filter(fn ($run) => in_array($run['conclusion'], self::FAILED_CONCLUSIONS, true))->take(self::MAX_FAILED_CHECKS) as $run) {
            $content .= "\n\n".$this->describe($installationId, $repository->full_name, $run);
        }

        return ['content' => $content, 'error' => false];
    }

    /** Short summary of what this reply read, for the team to see. */
    public function summary(): ?string
    {
        return $this->read ? 'read the CI checks' : null;
    }

    /**
     * A failed check as Markdown: its title and summary, annotations and the end of its log.
     *
     * @param  array{id: int, name: string, app: string, title: string, summary: string, text: string}  $run
     */
    public function describe(int $installationId, string $fullName, array $run): string
    {
        $text = "### {$run['name']}";

        foreach (['title', 'summary'] as $field) {
            if (trim($run[$field]) !== '') {
                $text .= "\n".Str::limit(trim($run[$field]), 1500);
            }
        }

        try {
            $annotations = array_filter($this->github->checkRunAnnotations($installationId, $fullName, $run['id']), fn ($a) => $a['level'] !== 'notice');
        } catch (Throwable) {
            $annotations = [];
        }

        foreach (array_slice($annotations, 0, 20) as $a) {
            $where = $a['path'] !== '' && $a['path'] !== '.github' ? '`'.$a['path'].($a['line'] ? ":{$a['line']}" : '').'` ' : '';
            $text .= "\n- {$where}".Str::limit(preg_replace('/\s+/', ' ', $a['message']), 500);
        }

        $log = $run['app'] === 'github-actions' ? $this->logTail($installationId, $fullName, $run['id']) : null;

        if ($log !== null) {
            $text .= "\n\nEnd of the log:\n```\n{$log}\n```";
        } elseif (trim($run['text']) !== '') {
            $text .= "\n\n```\n".Str::limit(trim($run['text']), self::MAX_LOG_CHARS)."\n```";
        }

        return $text;
    }

    /** The end of a job's log, where the failure usually is, without timestamps or colour codes. */
    private function logTail(int $installationId, string $fullName, int $jobId): ?string
    {
        try {
            $log = $this->github->actionsJobLog($installationId, $fullName, $jobId);
        } catch (Throwable) {
            return null;
        }

        if ($log === null || trim($log) === '') {
            return null;
        }

        $log = preg_replace('/\e\[[0-9;]*m/', '', $log);
        $log = preg_replace('/^\d{4}-\d\d-\d\dT[\d:.]+Z ?/m', '', $log);
        $tail = mb_substr(trim($log), -self::MAX_LOG_CHARS);

        return str_replace('```', "'''", $tail);
    }
}
