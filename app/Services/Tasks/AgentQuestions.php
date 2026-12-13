<?php

namespace App\Services\Tasks;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The agent's ask_questions tool: questions with a few options each, which the task page shows as an
 * answer card instead of leaving them buried in a long reply. The person's answers go back to the agent
 * as one ordinary message, so the conversation history stays plain text.
 */
class AgentQuestions
{
    public const TOOL = 'ask_questions';

    public const MAX_QUESTIONS = 6;

    public const MAX_OPTIONS = 4;

    /** The answer card's own choice for a free-text answer. */
    public const OTHER = 'other';

    /** @return array<string, mixed> */
    public static function definition(): array
    {
        return [
            'name' => self::TOOL,
            'description' => 'Ask the team questions you need answered before you can go on. Pilot shows them as a card where people pick an option for each question, or write their own answer, and sends all the answers back to you in one message. Call it at most once, as the last thing in your reply; your reply ends there. Write any findings that explain the questions as normal text before calling it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'questions' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_QUESTIONS,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'question' => ['type' => 'string', 'description' => 'One short, specific question'],
                                'context' => ['type' => 'string', 'description' => 'Optional. One or two sentences on why you ask or what you found'],
                                'options' => [
                                    'type' => 'array',
                                    'minItems' => 2,
                                    'maxItems' => self::MAX_OPTIONS,
                                    'description' => 'The likely answers. People can always write their own instead, so don\'t add an "other" option',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'label' => ['type' => 'string', 'description' => 'A few words, such as "Yes" or "Use litres"'],
                                            'description' => ['type' => 'string', 'description' => 'Optional. What choosing this means'],
                                        ],
                                        'required' => ['label'],
                                    ],
                                ],
                                'recommended' => ['type' => 'integer', 'description' => 'Optional. The index, from 0, of the option you recommend'],
                            ],
                            'required' => ['question', 'options'],
                        ],
                    ],
                ],
                'required' => ['questions'],
            ],
        ];
    }

    /**
     * Cleans up the tool's input into what the card shows. Model output is untrusted, so anything
     * malformed is dropped and lengths are capped; null when no usable question is left.
     *
     * @param  array<string, mixed>  $input
     * @return list<array{question: string, context: ?string, options: list<array{label: string, description: ?string}>, recommended: ?int}>|null
     */
    public static function parse(array $input): ?array
    {
        $text = fn ($value, int $limit) => is_string($value) && trim($value) !== '' ? Str::limit(Str::squish($value), $limit) : null;
        $questions = [];

        foreach (array_slice(is_array($input['questions'] ?? null) ? $input['questions'] : [], 0, self::MAX_QUESTIONS) as $item) {
            $question = is_array($item) ? $text($item['question'] ?? null, 300) : null;
            $options = [];

            foreach (is_array($item['options'] ?? null) ? $item['options'] : [] as $option) {
                $label = is_array($option) ? $text($option['label'] ?? null, 80) : $text($option, 80);

                if ($label !== null && count($options) < self::MAX_OPTIONS) {
                    $options[] = ['label' => $label, 'description' => is_array($option) ? $text($option['description'] ?? null, 200) : null];
                }
            }

            if ($question === null || count($options) < 2) {
                continue;
            }

            $recommended = $item['recommended'] ?? null;

            $questions[] = [
                'question' => $question,
                'context' => $text($item['context'] ?? null, 500),
                'options' => $options,
                'recommended' => is_int($recommended) && isset($options[$recommended]) ? $recommended : null,
            ];
        }

        return $questions ?: null;
    }

    /** The questions as text, for the agent's own view of the conversation. */
    public static function asText(array $questions): string
    {
        return collect($questions)->map(function (array $q, int $i) {
            $options = collect($q['options'])->map(fn (array $o, int $j) => '   '.chr(97 + $j).') '.$o['label']
                .($o['description'] ? " ({$o['description']})" : '')
                .($q['recommended'] === $j ? ' [recommended]' : ''))->implode("\n");

            return ($i + 1).'. '.$q['question'].($q['context'] ? "\n   {$q['context']}" : '')."\n".$options;
        })->prepend('(Asked the team, as an answer card:)')->implode("\n");
    }

    /**
     * The message that carries the person's answers back to the agent.
     *
     * @param  array<int, array{choice?: ?string, other?: ?string}>  $answers  keyed by question index
     */
    public static function answerBody(array $questions, array $answers, ?string $note): string
    {
        $lines = [];

        foreach ($questions as $i => $q) {
            $choice = $answers[$i]['choice'] ?? null;
            $other = trim((string) ($answers[$i]['other'] ?? ''));

            $answer = match (true) {
                $choice === self::OTHER && $other !== '' => $other,
                is_numeric($choice) && isset($q['options'][(int) $choice]) => $q['options'][(int) $choice]['label'],
                default => null,
            };

            $lines[] = ($i + 1).'. '.$q['question']."\n   ".($answer !== null ? "Answer: {$answer}" : 'No answer: use your judgement and say what you assumed.');
        }

        $note = trim((string) $note);

        if ($note === '' && collect($lines)->every(fn ($line) => str_contains($line, 'No answer:'))) {
            throw new InvalidArgumentException('Pick an answer to at least one question, or add a note.');
        }

        return "Answers to your questions:\n\n".implode("\n\n", $lines).($note !== '' ? "\n\nNote: {$note}" : '');
    }
}
