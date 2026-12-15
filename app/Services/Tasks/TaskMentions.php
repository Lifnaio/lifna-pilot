<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskNote;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A chat message that @mentions teammates becomes a note to them: anyone not yet on the task is
 * added, and everyone mentioned is emailed the note. Notes are for people, so the agent never sees
 * them (they live outside task_messages) and they don't start a reply.
 */
class TaskMentions
{
    public function __construct(private readonly TaskCollaborators $collaborators, private readonly AuditLogger $audit) {}

    /**
     * Teammates mentioned as "@Full Name". Matched against the team's members by name only, so a
     * mention can never reach someone outside the team. Longer names win, so "@Sam Patel" isn't
     * also read as "@Sam".
     *
     * @return Collection<int, User>
     */
    public function mentioned(Task $task, string $body): Collection
    {
        $found = collect();
        $remaining = $body;

        foreach ($this->collaborators->mentionable($task)->sortByDesc(fn (User $u) => mb_strlen($u->name)) as $person) {
            $pattern = '/(?<![\w@])@'.preg_quote($person->name, '/').'(?![\w])/iu';
            if (! preg_match($pattern, $remaining)) {
                continue;
            }

            if ($found->contains(fn (User $other) => mb_strtolower($other->name) === mb_strtolower($person->name))) {
                throw new InvalidArgumentException("Two teammates are called {$person->name}, so Pilot can't tell who you mean. Add them from the People card instead.");
            }

            $found->push($person);
            $remaining = preg_replace($pattern, '', $remaining);
        }

        return $found->values();
    }

    /** Posts the note if the message mentions anyone, and returns who it reached; null if it mentions nobody. */
    public function post(Task $task, User $actor, string $body): ?Collection
    {
        $mentioned = $this->mentioned($task, $body)->reject(fn (User $person) => $person->is($actor))->values();

        if ($mentioned->isEmpty()) {
            return null;
        }

        $new = $mentioned->reject(fn (User $person) => $task->involves($person));

        if ($new->isNotEmpty() && ! $this->collaborators->canShare($task, $actor)) {
            throw new InvalidArgumentException('Only the people on this task and team admins can bring someone new in. Mention someone already on the task, or ask them to add '.$new->pluck('name')->join(', ', ' and ').'.');
        }

        DB::transaction(function () use ($task, $actor, $body, $mentioned) {
            TaskNote::create(['task_id' => $task->id, 'user_id' => $actor->id, 'body' => $body, 'mentioned_user_ids' => $mentioned->pluck('id')->all()]);
            // The note's text stays out of the audit trail; who was mentioned is what matters there.
            $this->audit->record($task->project->organisation, $actor, 'task.note_posted', $task, ['mentioned' => $mentioned->pluck('id')->all()]);
        });

        foreach ($mentioned as $person) {
            if ($new->pluck('id')->contains($person->id)) {
                $this->collaborators->add($task, $actor, $person, $body);
            } else {
                $this->collaborators->email($task, $actor, $person, $body, added: false);
            }
        }

        return $mentioned;
    }
}
