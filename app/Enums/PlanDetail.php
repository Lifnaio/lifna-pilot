<?php

namespace App\Enums;

/** How much detail the agent puts into the plans it proposes for review. */
enum PlanDetail: string
{
    case Brief = 'brief';
    case Standard = 'standard';
    case Detailed = 'detailed';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function description(): string
    {
        return match ($this) {
            self::Brief => 'A short summary, the files involved and the main steps. Quick to read and cheaper to produce.',
            self::Standard => 'A summary, the files to change, the steps, how it will be tested, and any risks.',
            self::Detailed => 'File-by-file changes, numbered steps, the tests to add or update, risks and how to undo the change, and any assumptions.',
        };
    }

    /** The part of the agent's instructions that says what a plan must contain. */
    public function instruction(): string
    {
        return match ($this) {
            self::Brief => 'When you understand the task, propose a brief plan: a summary in two or three sentences, the files you expect to change, and the main steps as a short list. Mention testing or risks only where they matter. Keep the whole plan short enough to read in a minute.',
            self::Standard => 'When you understand the task, propose a plan with: a one-paragraph summary, the files you expect to change, the steps, how you will test it, and any risks.',
            self::Detailed => 'When you understand the task, propose a detailed plan with: a one-paragraph summary; each file you expect to change or add, with what changes in it and why; numbered implementation steps; the tests you will add or update and what each one checks; risks, edge cases and how to undo the change; and any assumptions you made.',
        };
    }
}
