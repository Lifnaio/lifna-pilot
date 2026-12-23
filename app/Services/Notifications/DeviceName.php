<?php

namespace App\Services\Notifications;

/** What to call a browser in the list of devices. Only a label: nothing Pilot does depends on it. */
class DeviceName
{
    public static function from(?string $agent, bool $touch = false): string
    {
        $agent = (string) $agent;
        $has = fn (string $word) => str_contains($agent, $word);

        $browser = match (true) {
            $has('Edg') => 'Edge',
            $has('SamsungBrowser') => 'Samsung Internet',
            $has('OPR/') => 'Opera',
            $has('Firefox/') || $has('FxiOS/') => 'Firefox',
            $has('Chrome/') || $has('CriOS/') => 'Chrome',
            // An app on the Home Screen leaves the word Safari out.
            $has('Safari/') || $has('AppleWebKit/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            $has('iPhone') => 'iPhone',
            $has('iPad') || ($has('Macintosh') && $touch) => 'iPad',
            $has('Android') => 'Android',
            $has('Macintosh') => 'Mac',
            $has('Windows') => 'Windows',
            $has('CrOS') => 'Chromebook',
            $has('Linux') => 'Linux',
            default => null,
        };

        return $system ? "{$browser} on {$system}" : $browser;
    }

    public static function icon(string $name): string
    {
        return match (true) {
            str_ends_with($name, 'iPhone'), str_ends_with($name, 'Android') => 'lucide:smartphone',
            str_ends_with($name, 'iPad') => 'lucide:tablet',
            default => 'lucide:monitor',
        };
    }
}
