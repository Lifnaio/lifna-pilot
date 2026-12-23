<?php

// What the script decides is tested in tests/js. There is no browser in this suite, so this guards the other half: the
// names the script sets are the ones the stylesheet and the task page use.
test('the task page follows the visible area while a phone keyboard is open', function () {
    $script = file_get_contents(resource_path('js/keyboard.js'));
    $styles = file_get_contents(resource_path('css/app.css'));

    foreach (['data-keyboard', 'data-keyboard-short', 'data-keyboard-tight', '--pilot-vh', '--pilot-vv-top'] as $name) {
        expect($script)->toContain("'{$name}'")->and($styles)->toContain($name);
    }

    expect($styles)->toMatch('/html\[data-keyboard\] \.pilot-workspace-main \{[^}]*top: var\(--pilot-vv-top, 0px\)/')
        ->and(file_get_contents(resource_path('views/tasks/show.blade.php')))
        ->toContain('data-task-header')
        ->toContain('data-task-thread')
        ->toContain('data-composer-dock');
});
