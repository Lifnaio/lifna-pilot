<?php

// There is no browser in this suite, so this only guards the two halves of the fix staying together: the script
// measures how far iOS moved the page, and the stylesheet moves the workspace by the same amount.
test('the task page follows the visible area while a phone keyboard is open', function () {
    expect(file_get_contents(resource_path('js/task-workspace.js')))
        ->toContain("setProperty('--pilot-vv-top'")
        ->toContain("viewport.addEventListener('scroll', update)")
        ->and(file_get_contents(resource_path('css/app.css')))
        ->toMatch('/html\[data-keyboard\] \.pilot-workspace-main \{[^}]*top: var\(--pilot-vv-top, 0px\)/');
});
