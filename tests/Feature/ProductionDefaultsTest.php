<?php

/** Reads a config file as it would be with these environment values. */
function configWith(string $file, array $environment): array
{
    [$env, $server] = [$_ENV, $_SERVER];
    $process = array_map(getenv(...), array_combine(array_keys($environment), array_keys($environment)));

    try {
        foreach ($environment as $name => $value) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
            if ($value !== null) {
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }

        return require config_path($file.'.php');
    } finally {
        [$_ENV, $_SERVER] = [$env, $server];
        foreach ($process as $name => $value) {
            $value === false ? putenv($name) : putenv("{$name}={$value}");
        }
    }
}

test('debug pages stay off in production even when APP_DEBUG is left on', function () {
    expect(configWith('app', ['APP_ENV' => 'production', 'APP_DEBUG' => 'true'])['debug'])->toBeFalse()
        ->and(configWith('app', ['APP_ENV' => 'local', 'APP_DEBUG' => 'true'])['debug'])->toBeTrue();
});

test('sessions are encrypted unless the operator turns it off', function () {
    expect(configWith('session', ['SESSION_ENCRYPT' => null])['encrypt'])->toBeTrue()
        ->and(configWith('session', ['SESSION_ENCRYPT' => 'false'])['encrypt'])->toBeFalse();
});
