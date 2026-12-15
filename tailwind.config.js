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
};
