<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\CurrentOrganisation;
use App\Services\Notifications\PushDevices;
use App\Services\Notifications\PushSettings;
use App\Services\Notifications\TaskPushes;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NotificationSettingsController extends Controller
{
    public function __construct(private readonly PushSettings $settings, private readonly PushDevices $devices) {}

    public function show(Request $request, CurrentOrganisation $current): View
    {
        $user = $request->user();
        $push = $this->settings->enabled();

        return view('settings.notifications', [
            'user' => $user,
            'push' => $push,
            'devices' => $push ? $this->devices->for($user) : collect(),
            'thisDevice' => $push ? $this->devices->current($request) : null,
            'teams' => $current->available($user),
        ]);
    }

    /** What to send, by push and by email. */
    public function update(Request $request): RedirectResponse
    {
        // Without push the page has no push switches, and leaving them out must not turn them off.
        $fields = [...User::EMAIL_PREFERENCES, ...($this->settings->enabled() ? User::PUSH_PREFERENCES : [])];
        $request->user()->update(collect($fields)->mapWithKeys(fn (string $field) => [$field => $request->boolean($field)])->all());

        return $this->saved('Notification settings saved.');
    }

    /** How notifications look on every device: the number on the icon and whether tasks are named. */
    public function updateDevices(Request $request): RedirectResponse
    {
        $request->user()->update(['app_badge' => $request->boolean('app_badge'), 'push_task_names' => $request->boolean('push_task_names')]);

        return $this->saved('Device settings saved.');
    }

    public function updateTeams(Request $request, TaskPushes $pushes): RedirectResponse
    {
        $user = $request->user();
        $on = array_map(intval(...), array_keys((array) $request->input('teams', [])));
        $back = false;

        // Only ever the person's own memberships, whatever ids were sent.
        foreach ($user->organisations()->get() as $team) {
            /** @var Organisation $team */
            $muted = ! in_array($team->id, $on, true);
            $back = $back || ($team->membership->push_muted && ! $muted);
            $user->organisations()->updateExistingPivot($team->id, ['push_muted' => $muted]);
        }

        if ($back) {
            // What built up while a team was off is in the bell, not news.
            $this->devices->for($user)->each(fn (PushDevice $device) => $pushes->catchUp($device));
        }

        return $this->saved('Team settings saved.');
    }

    private function saved(string $message): RedirectResponse
    {
        return redirect()->route('settings.notifications')->with('status', $message);
    }
}
