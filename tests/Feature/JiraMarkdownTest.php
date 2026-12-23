<?php

use App\Services\Jira\JiraMarkdown;

function adf(string $markdown): array
{
    return (new JiraMarkdown)->toAdf($markdown)['content'];
}

test('plan markdown becomes Jira formatting: headings, bold, italics, code and links', function () {
    expect(adf("## Files\n\n**Summary**\nThe *report* (`wa_promotions`) changes. See https://github.com/acme/shop/pull/7."))->toBe([
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Files']]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Summary', 'marks' => [['type' => 'strong']]],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'The '],
            ['type' => 'text', 'text' => 'report', 'marks' => [['type' => 'em']]],
            ['type' => 'text', 'text' => ' ('],
            ['type' => 'text', 'text' => 'wa_promotions', 'marks' => [['type' => 'code']]],
            ['type' => 'text', 'text' => ') changes. See '],
            ['type' => 'text', 'text' => 'https://github.com/acme/shop/pull/7', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://github.com/acme/shop/pull/7']]]],
            ['type' => 'text', 'text' => '.'],
        ]],
    ]);
});

test('bullet and numbered lists, nested lists and code blocks become Jira lists and code', function () {
    expect(adf("- `web/a.php`\n  - nested\n\n3. Open the basket\n4. Check VAT\n\n```php\necho 1;\n```"))->toBe([
        ['type' => 'bulletList', 'content' => [
            ['type' => 'listItem', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'web/a.php', 'marks' => [['type' => 'code']]]]],
                ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'nested']]]]]]],
            ]],
        ]],
        ['type' => 'orderedList', 'attrs' => ['order' => 3], 'content' => [
            ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Open the basket']]]]],
            ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Check VAT']]]]],
        ]],
        ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [['type' => 'text', 'text' => 'echo 1;']]],
    ]);
});

test('agent markdown cannot add script links or HTML, and headings inside lists stay valid for Jira', function () {
    expect(adf("[docs](javascript:alert(1)) <b>x</b>\n\n- # Big"))->toBe([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'docs'],
            ['type' => 'text', 'text' => ' '],
            ['type' => 'text', 'text' => '<b>'],
            ['type' => 'text', 'text' => 'x'],
            ['type' => 'text', 'text' => '</b>'],
        ]],
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Big', 'marks' => [['type' => 'strong']]]]]]]]],
    ]);
});

test('a quote inside a list or another quote keeps its text without the quote, which Jira would refuse', function () {
    $words = fn (string $text) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];

    expect(adf("- Rule\n\n  > Only once\n\n> Outer\n>\n> > Inner"))->toBe([
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$words('Rule'), $words('Only once')]]]],
        ['type' => 'blockquote', 'content' => [$words('Outer'), $words('Inner')]],
    ]);
});

test('a plan with everything in it nests only what Jira allows', function () {
    $plan = <<<'MD'
    ## Summary
    Change **`VatRate`** and see [the ticket](https://acme.atlassian.net/browse/SHOP-12).

    1. Update the rate
       - In `src/Vat.php`

         ```php
         return 0.2;
         ```

         > Only for the UK

         ### Why
         - Deeper still
    2. Test it

    > Risk: low
    >
    > - Old orders
    >
    > > Quoted twice

    ---

    | Repository | Change |
    |---|---|
    | acme/shop | Rate |
    MD;
    // What Atlassian's document schema lets each of these hold.
    $allowed = [
        'doc' => ['paragraph', 'heading', 'bulletList', 'orderedList', 'codeBlock', 'blockquote', 'rule'],
        'listItem' => ['paragraph', 'bulletList', 'orderedList', 'codeBlock'],
        'blockquote' => ['paragraph', 'bulletList', 'orderedList', 'codeBlock'],
        'bulletList' => ['listItem'], 'orderedList' => ['listItem'],
        'paragraph' => ['text', 'hardBreak'], 'heading' => ['text', 'hardBreak'], 'codeBlock' => ['text'],
    ];
    $check = function (array $node) use (&$check, $allowed): void {
        foreach ($node['content'] ?? [] as $child) {
            expect($allowed[$node['type']])->toContain($child['type']);
            $check($child);
        }
    };

    $document = (new JiraMarkdown)->toAdf($plan);
    $check($document);

    expect(array_column($document['content'], 'type'))->toBe(['heading', 'paragraph', 'orderedList', 'blockquote', 'rule', 'paragraph'])
        ->and(json_encode($document))->toContain('Only for the UK')->toContain('Deeper still')->toContain('Quoted twice')->toContain('return 0.2;');
});
