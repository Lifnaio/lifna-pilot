<?php

namespace App\Http\Controllers;

use App\Models\ChatFile;
use App\Models\ChatImage;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\Tasks\AgentQuestions;
use App\Services\Tasks\ChatImages;
use App\Services\Tasks\OvernightPlanner;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskDesigns;
use App\Services\Tasks\TaskMentions;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TaskStopper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class TaskMessageController extends Controller
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly TaskMentions $mentions,
        private readonly PullRequestSync $pullRequests,
    ) {}

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        $data = $request->validate([
            'body' => ['required_without_all:images,files,designs,fix_and_push', 'nullable', 'string', 'max:20000'],
            'fix_and_push' => ['nullable', 'boolean'],
            // Which of the task's repositories a Fix with Pilot is for, when it works on several.
            'repository_id' => ['nullable', 'integer'],
            'chat_model' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('pilot.ai.chat_models')))],
            'images' => ['array', 'max:'.config('pilot.chat_images.per_message')],
            // The service checks the bytes; this only stops oversized uploads early.
            'images.*' => ['file', 'max:'.intdiv((int) config('pilot.chat_images.max_bytes'), 1024)],
            // Figma designs from the message box; the service checks they are the sender's own.
            'designs' => ['array', 'max:'.TaskDesigns::LIMIT],
            'designs.*' => ['integer'],
            'files' => ['array', 'max:'.config('pilot.chat_files.per_message')],
            'files.*' => ['file', 'max:'.intdiv((int) config('pilot.chat_files.max_bytes'), 1024)],
        ], [
            'files.max' => 'Attach up to :max files to one message.',
            'files.*.max' => 'Each file can be up to '.Number::fileSize((int) config('pilot.chat_files.max_bytes')).'.',
            'body.required_without_all' => 'Write a message or attach a screenshot.',
            'images.max' => 'Attach up to :max screenshots to one message.',
            'images.*.max' => 'Each screenshot can be up to '.Number::fileSize((int) config('pilot.chat_images.max_bytes')).'.',
        ]);
        $body = (string) ($data['body'] ?? '');
        $images = $request->file('images', []);
        $files = $request->file('files', []);
        $designs = array_map(intval(...), $data['designs'] ?? []);
        // Errors go back to the message box: shown at the top of a long chat, they looked like the button did nothing.
        $toComposer = fn (string $error) => redirect()->to(route('projects.tasks.show', [$project, $task]).'#composer')
            ->withInput()->with('composer_error', $error);

        try {
            if ($request->has('chat_model')) {
                $this->tasks->chooseModel($task, $request->user(), $data['chat_model'] ?? null);
            }

            // Pilot often starts on a failed check before anyone presses the button, so show the fix rather than refuse it.
            if (($data['fix_and_push'] ?? false) && trim($body) === '' && $images === [] && $files === [] && $designs === []
                && $this->tasks->isFixingChecks($task, isset($data['repository_id']) ? (int) $data['repository_id'] : null)) {
                return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')
                    ->with('status', 'Pilot is already fixing the failed checks. You can follow it in the conversation.');
            }

            if ($images === [] && $files === [] && $designs === []) {
                $mentioned = $this->mentions->post($task, $request->user(), $body);
                if ($mentioned !== null) {
                    return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')
                        ->with('status', 'Note sent to '.$mentioned->pluck('name')->join(', ', ' and ').'. The agent doesn\'t see notes.');
                }
            } elseif ($this->mentions->mentioned($task, $body)->reject(fn ($person) => $person->is($request->user()))->isNotEmpty()) {
                // Notes are for people and screenshots are for the agent, so a message can't be both.
                return $toComposer('Notes to teammates can\'t carry screenshots, files or designs yet. Send the attachment to the agent without the @mention, or the note without the attachment.');
            }

            $message = $this->tasks->sendMessage($task, $request->user(), $body, (bool) ($data['fix_and_push'] ?? false), $images, isset($data['repository_id']) ? (int) $data['repository_id'] : null, $files, $designs);
        } catch (InvalidArgumentException $e) {
            return $toComposer($e->getMessage());
        }

        // The page this redirects to would otherwise ask GitHub about the pull request before showing the message.
        $this->pullRequests->postpone($task);

        return redirect()->to(route('projects.tasks.show', [$project, $task]).($message->isWaiting() ? '#waiting-'.$message->id : '#latest'));
    }

    public function answer(Request $request, Project $project, Task $task, TaskMessage $message): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        // Errors go back to the card itself: shown at the top of a long chat, they looked like nothing happened.
        $toCard = fn (string $error) => redirect()->to(route('projects.tasks.show', [$project, $task]).'#questions')
            ->withInput()->with('question_error', $error);

        $validator = Validator::make($request->all(), [
            'answers' => ['array', 'max:'.AgentQuestions::MAX_QUESTIONS],
            'answers.*.choice' => ['nullable', 'string', 'max:10'],
            'answers.*.other' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        if ($validator->fails()) {
            return $toCard($validator->errors()->first());
        }

        $data = $validator->validated();

        try {
            $this->tasks->answerQuestions($task, $message, $request->user(), $data['answers'] ?? [], $data['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $toCard($e->getMessage());
        }

        $this->pullRequests->postpone($task);

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }

    /** Serves a text file from the chat to members of the task's team as a download, never shown in the page. */
    public function file(Project $project, Task $task, ChatFile $file): Response
    {
        $this->authorize('view', $project);
        $text = $file->contents();
        abort_if($text === null, 404);

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file->filename, preg_replace('/[^A-Za-z0-9._-]/', '_', Str::ascii($file->filename)) ?: 'attachment.txt'),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Serves a screenshot from the chat to members of the task's team, never from a public URL. */
    public function image(Project $project, Task $task, ChatImage $image): Response
    {
        $this->authorize('view', $project);
        $bytes = $image->contents();
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => $image->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $image->filename, 'screenshot.'.pathinfo($image->path, PATHINFO_EXTENSION)),
            'X-Content-Type-Options' => 'nosniff',
            // Opened on its own, the file can't run anything or reach anywhere.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Only whoever added a screenshot may delete it, even if they can no longer chat: it may be the one thing they need to take back. */
    public function destroyImage(Request $request, Project $project, Task $task, ChatImage $image, ChatImages $images): RedirectResponse
    {
        $this->authorize('view', $project);
        abort_unless($image->user_id === $request->user()->id, 403);
        $images->remove($image, $request->user());

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')->with('status', 'Screenshot deleted.');
    }

    public function retry(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);

        try {
            $this->tasks->retry($task);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    public function stop(Request $request, Project $project, Task $task, TaskStopper $stopper): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);

        try {
            $stopper->stop($task, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', 'Pilot has stopped. Nothing more is pushed.');
    }

    public function replyNow(Request $request, Project $project, Task $task, OvernightPlanner $overnight): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);

        if ($task->isWaitingForPickup()) {
            return back()->with('error', 'Pick up this ticket first.');
        }

        if (! $overnight->replyNow($task)) {
            return back()->with('error', 'There is no overnight reply waiting.');
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }
}
