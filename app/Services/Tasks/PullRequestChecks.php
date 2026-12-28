<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\GitHub\GitHubApp;
use App\Services\Logs\LogRedactor;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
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

    /** People get more of the log than the agent does; the viewer draws only its last lines anyway. */
    private const MAX_SHOWN_LOG_CHARS = 60000;

    private const MAX_FAILED_CHECKS = 5;

    /**
     * The names of the checks that failed, each once and always in the same order, so two readings can be compared.
     *
     * @param  iterable<array{name: string, conclusion: ?string}>  $runs
     * @return list<string>
     */
    public static function failedNames(iterable $runs): array
    {
        return collect($runs)->filter(fn (array $run) => in_array($run['conclusion'], self::FAILED_CONCLUSIONS, true))
            ->pluck('name')->unique()->sort()->values()->all();
    }

    private Task $task;

    /** @var Collection<int, Task> one per repository whose pull request is open on GitHub */
    private Collection $legs;

    private bool $read = false;

    public function __construct(private readonly GitHubApp $github, private readonly LogRedactor $redactor) {}

    /** Starts a fresh reply, or returns null when the task has no open GitHub pull request. */
    public function start(Task $task): ?static
    {
        $legs = $this->github->isConfigured()
            ? $task->openLegs()->filter(fn (Task $leg) => $leg->repository?->installation && ! $leg->repository->isGitLab())->values()
            : new Collection;

        if ($legs->isEmpty()) {
            return null;
        }

        $this->legs = $legs;
        $this->task = $legs->first();
        $this->read = false;

        return $this;
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        if ($this->legs->count() > 1) {
            return [
                'name' => self::TOOL,
                'description' => 'Read the CI checks on the latest commit of this task\'s open pull requests: each check\'s result and, for failed ones, their annotations and the end of the log. Use it whenever checks fail or the team mentions CI, before working out the cause. Pass repository to read one pull request, or leave it out for all of them.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'repository' => ['type' => 'string', 'enum' => $this->legs->map(fn (Task $leg) => $leg->repository->full_name)->all()],
                ]],
            ];
        }

        return [
            'name' => self::TOOL,
            'description' => 'Read the CI checks on the latest commit of this task\'s open pull request: each check\'s result and, for failed ones, their annotations and the end of the log. Use it whenever checks fail or the team mentions CI, before working out the cause. Takes no input.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{content: string, error: bool}
     */
    public function run(array $input = []): array
    {
        $this->read = true;

        if ($this->legs->count() === 1) {
            return $this->checksOn();
        }

        $asked = $this->legs->filter(fn (Task $leg) => ! isset($input['repository']) || $leg->repository->full_name === $input['repository']);
        $results = $asked->map(function (Task $leg) {
            $this->task = $leg;

            return ['repository' => $leg->repository->full_name, ...$this->checksOn()];
        });

        return $results->isEmpty()
            ? ['content' => 'This task has no open pull request in that repository.', 'error' => true]
            : ['content' => $results->map(fn (array $result) => "## {$result['repository']}\n{$result['content']}")->implode("\n\n"), 'error' => $results->every(fn (array $result) => $result['error'])];
    }

    /** @return array{content: string, error: bool} */
    private function checksOn(): array
    {
        $repository = $this->task->repository;
        $installationId = (int) $repository->installation->installation_id;
        $number = (int) $this->task->pull_request_number;

        try {
            $sha = $this->github->pullRequest($installationId, $repository->full_name, $number)['head_sha'] ?? null;
            $runs = $sha ? collect($this->github->checkRuns($installationId, $repository->full_name, $sha)) : null;
        } catch (RequestException $e) {
            return $e->response->status() === 403 && ! GitHubApp::isRateLimited($e->response)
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

        $failed = $runs->filter(fn ($run) => in_array($run['conclusion'], self::FAILED_CONCLUSIONS, true));

        return ['content' => $content.$this->describeAll($installationId, $repository->full_name, $failed), 'error' => false];
    }

    /** Short summary of what this reply read, for the team to see. */
    public function summary(): ?string
    {
        return $this->read ? 'read the CI checks' : null;
    }

    /**
     * The failed checks as Markdown, each after a blank line. Checks that failed on the same error are described once:
     * one broken install step fails every job that needs it, and repeating its log for each buries what went wrong.
     *
     * @param  Collection<int, array{id: int, name: string, app: string, title: string, summary: string, text: string}>  $failed
     */
    public function describeAll(int $installationId, string $fullName, Collection $failed): string
    {
        return $failed->take(self::MAX_FAILED_CHECKS)
            ->map(function (array $run) use ($installationId, $fullName) {
                $annotations = $this->annotations($installationId, $fullName, $run['id']);
                $errors = array_values(array_filter($annotations, fn ($a) => $a['level'] === 'failure' && ! $this->onlyExitCode($a)));

                return ['run' => $run, 'annotations' => $annotations,
                    // Without an error of its own, nothing says that a check shares another's cause.
                    'cause' => $errors === [] ? "check {$run['id']}" : json_encode([trim($run['title']), trim($run['summary']), $errors])];
            })
            ->groupBy('cause')
            ->map(fn (Collection $same) => "\n\n".$this->describe($installationId, $fullName, $same->first()['run'], $same->first()['annotations'], $same->pluck('run.name')->all()))
            ->implode('');
    }

    /**
     * A failed check as Markdown: its title and summary, annotations and the end of its log.
     *
     * @param  array{id: int, name: string, app: string, title: string, summary: string, text: string}  $run
     * @param  list<array{path: string, line: ?int, level: string, message: string}>|null  $annotations  read already, or null to read them
     * @param  list<string>  $names  every check this stands for
     */
    public function describe(int $installationId, string $fullName, array $run, ?array $annotations = null, array $names = []): string
    {
        $text = '### '.(count($names) > 1 ? collect($names)->join(', ', ' and ') : $run['name']);

        if (count($names) > 1) {
            $text .= "\nThese ".count($names).' checks failed on the same error, so it is shown once.';
        }

        foreach (['title', 'summary'] as $field) {
            if (trim($run[$field]) !== '') {
                $text .= "\n".Str::limit(trim($run[$field]), 1500);
            }
        }

        foreach (array_slice($annotations ?? $this->annotations($installationId, $fullName, $run['id']), 0, 20) as $a) {
            $where = $a['path'] !== '' && $a['path'] !== '.github' ? '`'.$a['path'].($a['line'] ? ":{$a['line']}" : '').'` ' : '';
            $text .= "\n- {$where}".Str::limit(preg_replace('/\s+/', ' ', $a['message']), 500);
        }

        $log = $run['app'] === 'github-actions' ? $this->logTail($installationId, $fullName, $run['id']) : null;

        if ($log !== null) {
            $text .= "\n\nEnd of the log:\n```\n{$log}\n```";
        } elseif (trim($run['text']) !== '') {
            $text .= "\n\n```\n".Str::limit(trim($run['text']), self::MAX_LOG_CHARS)."\n```";
        } elseif ($run['app'] === 'github-actions') {
            $text .= "\n\nPilot couldn't read this check's log. If that keeps happening, give Pilot's GitHub App read-only access to Actions on GitHub, or paste the failing lines here.";
        }

        // Goes into the conversation and to the AI provider, and a check can print whatever its author likes.
        return $this->redactor->redactSecrets($text);
    }

    /**
     * What a check marked, errors first, without what says nothing about the failure: GitHub's own notices about old
     * actions, and the exit code when something better is there.
     *
     * @return list<array{path: string, line: ?int, level: string, message: string}>
     */
    private function annotations(int $installationId, string $fullName, int $runId): array
    {
        try {
            $annotations = collect($this->github->checkRunAnnotations($installationId, $fullName, $runId));
        } catch (Throwable) {
            return [];
        }

        $annotations = $annotations
            ->reject(fn ($a) => $a['level'] === 'notice' || ($a['level'] === 'warning' && preg_match('/^(?:Node\.js \d+ (?:actions are|is) deprecated|The `?(?:set-output|save-state|set-env|add-path)`? command is deprecated)/', $a['message'])))
            ->sortBy(fn ($a) => $a['level'] === 'failure' ? 0 : 1)
            ->values();
        $telling = $annotations->reject(fn ($a) => $this->onlyExitCode($a));

        return ($telling->contains('level', 'failure') ? $telling : $annotations)->values()->all();
    }

    /** @param  array{message: string}  $annotation */
    private function onlyExitCode(array $annotation): bool
    {
        return preg_match('/^Process completed with exit code \d+\.?$/', trim($annotation['message'])) === 1;
    }

    /**
     * The failed checks on the latest commit of one leg's pull request, with the end of each log, for people to read in
     * Pilot's log viewer. Logs are repository output, so they are shown as text and never interpreted.
     *
     * @return array{error: ?string, sha: ?string, checks: list<array{name: string, title: string, summary: string, log: ?string}>}
     */
    public function failedLogs(Task $leg): array
    {
        $repository = $leg->repository;

        if (! $this->github->isConfigured() || ! $repository?->installation || $repository->isGitLab() || ! $leg->pull_request_number) {
            return ['error' => 'Pilot can only show logs for GitHub pull requests it can read.', 'sha' => null, 'checks' => []];
        }

        $installationId = (int) $repository->installation->installation_id;

        try {
            $sha = $this->github->pullRequest($installationId, $repository->full_name, (int) $leg->pull_request_number)['head_sha'] ?? null;
            $runs = $sha ? collect($this->github->checkRuns($installationId, $repository->full_name, $sha)) : collect();
        } catch (Throwable) {
            return ['error' => 'Pilot couldn\'t read the checks from GitHub just now. Try again in a minute.', 'sha' => null, 'checks' => []];
        }

        $checks = $runs->filter(fn ($run) => in_array($run['conclusion'], self::FAILED_CONCLUSIONS, true))->take(self::MAX_FAILED_CHECKS)
            ->map(fn ($run) => [
                'name' => $run['name'],
                'title' => trim($run['title']),
                'summary' => $this->redactor->redactSecrets(trim($run['summary'])),
                'log' => $run['app'] === 'github-actions' ? $this->logTail($installationId, $repository->full_name, $run['id'], self::MAX_SHOWN_LOG_CHARS) : ($this->redactor->redactSecrets(trim($run['text'])) ?: null),
            ])->values()->all();

        return ['error' => null, 'sha' => $sha, 'checks' => $checks];
    }

    /** The end of a job's log, where the failure usually is, without timestamps or colour codes. */
    private function logTail(int $installationId, string $fullName, int $jobId, int $limit = self::MAX_LOG_CHARS): ?string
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
        $log = trim($log);

        // GitHub tidies up after the step that failed, which can push the failure itself out of what is kept.
        if (($error = strrpos($log, '##[error]')) !== false && ($cleanup = strpos($log, "\nPost job cleanup.", $error)) !== false) {
            $log = rtrim(substr($log, 0, $cleanup));
        }

        $tail = mb_substr($log, -$limit);

        // A cut can fall between a secret and the name that gives it away, so the broken first line goes.
        if ($tail !== $log) {
            $tail = Str::contains($tail, "\n") ? Str::after($tail, "\n") : '';
        }

        $tail = $this->redactor->redactSecrets($tail);

        return str_replace('```', "'''", $tail);
    }
}
