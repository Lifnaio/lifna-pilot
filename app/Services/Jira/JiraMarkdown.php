<?php

namespace App\Services\Jira;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Turns the Markdown that plans and replies are written in into Atlassian Document Format, which is what Jira shows
 * as formatting; Jira's API takes Markdown only as literal text. The Markdown comes from the agent, so HTML stays
 * literal text and links keep only http(s) addresses.
 */
class JiraMarkdown
{
    /** @return array{type: 'doc', version: 1, content: list<array<string, mixed>>} */
    public function toAdf(string $markdown): array
    {
        $environment = new Environment;
        $environment->addExtension(new CommonMarkCoreExtension);
        // Bare addresses such as a pull request link become links, as they would in GitHub.
        $environment->addExtension(new AutolinkExtension);
        $document = (new MarkdownParser($environment))->parse(trim($markdown));

        return ['type' => 'doc', 'version' => 1, 'content' => $this->blocks($document, true)];
    }

    /** @return list<array<string, mixed>> */
    private function blocks(Node $parent, bool $topLevel = false): array
    {
        $blocks = [];

        foreach ($parent->children() as $node) {
            $block = match (true) {
                // Jira allows headings and rules only at the top of a comment, not inside lists or quotes.
                $node instanceof Heading && $topLevel => ['type' => 'heading', 'attrs' => ['level' => $node->getLevel()], 'content' => $this->inlines($node)],
                $node instanceof Heading => ['type' => 'paragraph', 'content' => $this->inlines($node, [['type' => 'strong']])],
                $node instanceof Paragraph => ['type' => 'paragraph', 'content' => $this->inlines($node)],
                $node instanceof ListBlock => $this->list($node),
                $node instanceof FencedCode => $this->code($node->getLiteral(), $node->getInfoWords()[0] ?? null),
                $node instanceof IndentedCode => $this->code($node->getLiteral()),
                // Jira refuses the whole comment if a quote sits inside a list or another quote, so its text is kept without the quote.
                $node instanceof BlockQuote && ! $topLevel => $this->blocks($node),
                $node instanceof BlockQuote => ['type' => 'blockquote', 'content' => $this->blocks($node) ?: [['type' => 'paragraph', 'content' => []]]],
                $node instanceof ThematicBreak && $topLevel => ['type' => 'rule'],
                $node instanceof HtmlBlock => ['type' => 'paragraph', 'content' => $this->text(rtrim($node->getLiteral()))],
                default => null,
            };

            if ($block !== null) {
                array_push($blocks, ...(array_is_list($block) ? $block : [$block]));
            }
        }

        return $blocks;
    }

    /** @return array<string, mixed> */
    private function list(ListBlock $list): array
    {
        $items = [];

        foreach ($list->children() as $item) {
            if ($item instanceof ListItem) {
                $content = $this->blocks($item);
                // A list item must start with a paragraph, even an empty "- " one.
                $items[] = ['type' => 'listItem', 'content' => ($content[0]['type'] ?? null) === 'paragraph' ? $content : [['type' => 'paragraph', 'content' => []], ...$content]];
            }
        }

        return $list->getListData()->type === ListBlock::TYPE_ORDERED
            ? ['type' => 'orderedList', 'attrs' => ['order' => max(1, (int) $list->getListData()->start)], 'content' => $items]
            : ['type' => 'bulletList', 'content' => $items];
    }

    /** @return array<string, mixed> */
    private function code(string $literal, ?string $language = null): array
    {
        $literal = rtrim($literal, "\n");

        return array_filter([
            'type' => 'codeBlock',
            'attrs' => $language !== null && preg_match('/^[\w+#.-]{1,30}$/', $language) ? ['language' => $language] : null,
            'content' => $this->text($literal),
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private function inlines(Node $parent, array $marks = []): array
    {
        $content = [];

        foreach ($parent->children() as $node) {
            array_push($content, ...match (true) {
                $node instanceof Text => $this->text($node->getLiteral(), $marks),
                // Line breaks the author typed are kept, as the plain text comments always did.
                $node instanceof Newline => [['type' => 'hardBreak']],
                $node instanceof Strong => $this->inlines($node, [...$marks, ['type' => 'strong']]),
                $node instanceof Emphasis => $this->inlines($node, [...$marks, ['type' => 'em']]),
                // Jira allows a code mark only alongside a link.
                $node instanceof Code => $this->text($node->getLiteral(), [...array_filter($marks, fn ($mark) => $mark['type'] === 'link'), ['type' => 'code']]),
                $node instanceof Link => $this->inlines($node, $this->isWebAddress($node->getUrl()) ? [...$marks, ['type' => 'link', 'attrs' => ['href' => $node->getUrl()]]] : $marks),
                $node instanceof Image => $this->text($node->getUrl(), $this->isWebAddress($node->getUrl()) ? [...$marks, ['type' => 'link', 'attrs' => ['href' => $node->getUrl()]]] : $marks),
                $node instanceof HtmlInline => $this->text($node->getLiteral(), $marks),
                default => $this->inlines($node, $marks),
            });
        }

        return $content;
    }

    /**
     * @param  list<array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private function text(string $text, array $marks = []): array
    {
        if ($text === '') {
            return [];
        }

        return [array_filter(['type' => 'text', 'text' => $text, 'marks' => array_values($marks) ?: null], fn ($value) => $value !== null)];
    }

    private function isWebAddress(string $url): bool
    {
        return preg_match('#^https?://#i', $url) === 1;
    }
}
