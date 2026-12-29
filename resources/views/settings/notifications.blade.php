@php
    $kinds = [
        ['when_needed', 'Tasks that need me', 'A plan to approve, a question to answer, a merge conflict to resolve or a Jira comment to post.'.($push ? ' Push also covers pull requests that are ready to merge.' : '')],
        ['review_requests', 'Review requests', 'Someone asks you to review a plan, adds you to a task or mentions you.'],
        ['testing_requests', 'Testing requests', 'Someone asks you to test a change on its preview, or a merged change is ready for testing.'],
        ['failures', 'Failures on my tasks', 'A build or reply fails, or checks keep failing after Pilot\'s automatic fixes, on a task you picked up.'],
    ];
    $channels = $push ? ['push' => 'Push', 'email' => 'Email'] : ['email' => 'Email'];
    $rows = array_map(fn ($kind) => ['label' => $kind[1], 'description' => $kind[2], 'fields' => collect($channels)
        ->map(fn ($label, $channel) => ['name' => "{$channel}_{$kind[0]}", 'checked' => $user->{"{$channel}_{$kind[0]}"}])->all()], $kinds);
@endphp
<x-settings-page current="notifications" title="Notifications" subtitle="Yours, in every team you belong to.">
    <x-lifna::settings-section id="push" title="Push notifications" description="Alerts on this device, even when Pilot is closed. Your device's own notification settings and Focus modes still apply. Turning push on or off here takes effect straight away; every other switch on this page waits for its Save button.">
        @if ($push)
            <x-lifna::push-device app="Pilot" :device="$thisDevice?->name" :registered="$thisDevice && $thisDevice->stopped_at === null" />
        @else
            <x-lifna::settings-row label="Not set up here" description="Whoever runs this installation hasn't turned push notifications on. The bell and email work as usual." data-push-off />
        @endif
        @if ($devices->isNotEmpty())
            <form id="device-settings" method="POST" action="{{ route('settings.notifications.devices') }}" class="divide-y divide-line">
                @csrf
                @method('PUT')
                <x-lifna::settings-row label="Number on the app icon" description="How many tasks need you, across your teams. Shows where your device supports it." for="app_badge">
                    <x-lifna::toggle id="app_badge" name="app_badge" value="1" :checked="$user->app_badge" aria-describedby="app_badge-description" />
                </x-lifna::settings-row>
                <x-lifna::settings-row label="Show task names" description="Off, a notification says what is needed and in which team, so a locked screen gives nothing away." for="push_task_names">
                    <x-lifna::toggle id="push_task_names" name="push_task_names" value="1" :checked="$user->push_task_names" aria-describedby="push_task_names-description" />
                </x-lifna::settings-row>
            </form>
            <x-lifna::settings-row stacked label="Your devices">
                <x-lifna::device-list :devices="$devices->map(fn ($device) => [
                    'name' => $device->name,
                    'detail' => 'Last used '.$device->last_used_at?->diffForHumans(),
                    'current' => $device->is($thisDevice),
                    'icon' => \App\Services\Notifications\DeviceName::icon($device->name),
                    'action' => route('push.device.destroy', $device),
                ])->all()" />
            </x-lifna::settings-row>
            <x-slot:footer>
                <x-lifna::button size="sm" form="device-settings">Save device settings</x-lifna::button>
            </x-slot:footer>
        @endif
    </x-lifna::settings-section>

    <form method="POST" action="{{ route('settings.notifications.update') }}" data-notification-settings>
        @csrf
        @method('PUT')
        <x-lifna::settings-section id="emails" title="What to send" class="!border-t !pt-8"
            :description="($push ? 'Push arrives straight away. ' : '').'Email goes to '.$user->email.', and Pilot waits '.\App\Services\Tasks\AttentionEmails::DELAY_MINUTES.' minutes first in case you\'ve already dealt with it. Requests from a teammate are emailed at once.'">
            <x-lifna::preference-grid :columns="$channels" :rows="$rows" />
            <x-slot:footer>
                <x-lifna::button size="sm">Save what to send</x-lifna::button>
            </x-slot:footer>
        </x-lifna::settings-section>
    </form>

    @if ($push && $teams->count() > 1)
        <form method="POST" action="{{ route('settings.notifications.teams') }}">
            @csrf
            @method('PUT')
            <x-lifna::settings-section id="teams" title="Teams" class="!border-t !pt-8" description="Turn a team off to leave it out of push notifications and the number on the app icon. Email isn't affected.">
                @foreach ($teams as $team)
                    <x-lifna::settings-row :label="$team->name" :for="'team-'.$team->id">
                        <x-lifna::toggle :id="'team-'.$team->id" name="teams[{{ $team->id }}]" value="1" :checked="! $team->membership->push_muted" />
                    </x-lifna::settings-row>
                @endforeach
                <x-slot:footer>
                    <x-lifna::button size="sm">Save team settings</x-lifna::button>
                </x-slot:footer>
            </x-lifna::settings-section>
        </form>
    @endif
</x-settings-page>
