import lifnaPreset from '@lifnaio/ui/tailwind/preset';

export default {
    presets: [lifnaPreset],
    content: [
        './resources/views/**/*.blade.php',
        './app/**/*.php',
        './resources/js/**/*.js',
        // The npm copy of lifna-ui's components lets a CSS build run without `composer install`.
        './node_modules/@lifnaio/ui/resources/views/**/*.blade.php',
    ],
    theme: {
        extend: {
            colors: {
                // Stand-in for lifna-ui v0.3.1's terminal colours (log viewer): logs stay dark in both themes.
                terminal: {
                    DEFAULT: 'rgb(var(--lifna-terminal) / <alpha-value>)',
                    header: 'rgb(var(--lifna-terminal-header) / <alpha-value>)',
                    line: 'rgb(var(--lifna-terminal-line) / <alpha-value>)',
                    fg: 'rgb(var(--lifna-terminal-fg) / <alpha-value>)',
                    muted: 'rgb(var(--lifna-terminal-muted) / <alpha-value>)',
                    error: 'rgb(var(--lifna-terminal-error) / <alpha-value>)',
                    'error-bg': 'rgb(var(--lifna-terminal-error-bg) / <alpha-value>)',
                    warning: 'rgb(var(--lifna-terminal-warning) / <alpha-value>)',
                    success: 'rgb(var(--lifna-terminal-success) / <alpha-value>)',
                },
            },
        },
    },
};
