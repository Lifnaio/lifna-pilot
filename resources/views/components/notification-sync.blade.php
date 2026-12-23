{{-- Keeps the installed app's icon in step, or clears it where nobody is signed in (docs/notifications.md). --}}
@auth
    @php
        $pushSettings = app(\App\Services\Notifications\PushSettings::class);
        $pushOn = $pushSettings->enabled();
    @endphp
    <x-lifna::notification-sync :state="route('push.state', absolute: false)" :devices="route('push.device', absolute: false)" :test="route('push.test', absolute: false)"
        :worker="route('service-worker', absolute: false)" :public-key="$pushOn ? $pushSettings->publicKey() : null"
        :registered="$pushOn && app(\App\Services\Notifications\PushDevices::class)->current(request()) !== null"
        :every="\App\Services\Demo\DemoMode::active() ? null : 120" />
@else
    <x-lifna::notification-sync />
@endauth
