<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePushDeviceRequest;
use App\Models\PushDevice;
use App\Services\Notifications\NotificationBadge;
use App\Services\Notifications\PushDevices;
use App\Services\Notifications\PushSender;
use App\Services\Notifications\PushSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PushDeviceController extends Controller
{
    public function __construct(private readonly PushDevices $devices, private readonly PushSettings $settings) {}

    /** What the installed app needs to put its icon right, and whether this browser's registration still stands. */
    public function state(Request $request, NotificationBadge $badge): JsonResponse
    {
        $device = $this->settings->enabled() ? $this->devices->current($request) : null;
        $device && $this->devices->used($device);

        return response()->json([
            'badge' => $badge->current($request->user()),
            'device' => $device ? ['expired' => $device->stopped_because === PushDevice::EXPIRED, 'endpoint' => $device->endpoint_hash] : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(StorePushDeviceRequest $request): JsonResponse
    {
        abort_unless($this->settings->enabled(), 404);
        $this->devices->register($request, $request->user(), $request->validated());

        return response()->json(['message' => 'Push notifications are on for this device.']);
    }

    public function destroyCurrent(Request $request): JsonResponse
    {
        if ($device = $this->devices->current($request)) {
            $this->devices->remove($device, $request->user());
        }

        return response()->json(['message' => 'Push notifications are off for this device.']);
    }

    public function destroy(Request $request, int $device): RedirectResponse
    {
        // Someone else's device answers the same as one that doesn't exist.
        $found = PushDevice::query()->where('user_id', $request->user()->id)->findOrFail($device);
        $this->devices->remove($found, $request->user());

        return redirect()->route('settings.notifications')->with('status', "Removed {$found->name}. It won't get notifications any more.");
    }

    public function test(Request $request, PushSender $sender, NotificationBadge $badge): JsonResponse
    {
        $device = $this->devices->current($request);

        if (! $device || $device->stopped_at !== null) {
            return response()->json(['message' => 'This device isn\'t registered any more. Reload the page and turn notifications on again.'], 422);
        }

        // Sent while the person waits, because whether it was accepted is what they want to know.
        $outcome = $sender->send($device, [
            'title' => 'Notifications are working',
            'body' => 'Pilot will tell you here when a task needs you.',
            'tag' => 'test',
            'url' => route('settings.notifications', absolute: false),
            'badge' => $badge->current($request->user()),
        ]);

        return match ($outcome) {
            PushSender::SENT => response()->json(['message' => 'Sent. If nothing appears, check that your device allows notifications from Pilot and isn\'t in a Focus or Do Not Disturb mode.']),
            PushSender::GONE => response()->json(['message' => 'This device\'s registration has expired. Reload the page to renew it, then try again.'], 422),
            PushSender::LATER => response()->json(['message' => 'The push service didn\'t answer. Try again in a few minutes.'], 503),
            default => response()->json(['message' => 'The push service refused the notification. Whoever runs this installation can find the reason in its log.'], 502),
        };
    }
}
