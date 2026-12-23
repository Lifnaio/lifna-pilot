<?php

namespace App\Services\Notifications;

use App\Models\PushDevice;
use App\Models\User;
use App\Services\Accounts\AccountAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

/**
 * The browsers someone turned push notifications on in. Each belongs to one person at a time: signing out pauses it, and
 * someone else turning notifications on in the same browser takes it over.
 */
class PushDevices
{
    /** Says which device a browser is. Encrypted by Laravel, and only ever trusted together with who is signed in. */
    public const COOKIE = 'pilot_push_device';

    private const PER_PERSON = 20;

    private const KEEP_STOPPED_DAYS = 30;

    public function __construct(
        private readonly PushSettings $settings,
        private readonly TaskPushes $pushes,
        private readonly AccountAudit $audit,
    ) {}

    /** The signed-in person's own device that this browser is, if it is one. */
    public function current(Request $request, ?User $user = null): ?PushDevice
    {
        $user ??= $request->user();
        $id = $request->cookie(self::COOKIE);

        return $user && is_numeric($id) ? PushDevice::query()->where('user_id', $user->id)->find((int) $id) : null;
    }

    /** @param  array{endpoint: string, keys: array{p256dh: string, auth: string}, touch?: bool}  $subscription */
    public function register(Request $request, User $user, array $subscription): PushDevice
    {
        $hash = hash('sha256', $subscription['endpoint']);

        [$device, $new] = DB::transaction(function () use ($request, $user, $subscription, $hash) {
            // Whoever used this browser before no longer hears anything through it.
            PushDevice::query()->where('endpoint_hash', $hash)->where('user_id', '!=', $user->id)->delete();

            // A browser that renewed its subscription is the same device with a new address.
            $device = PushDevice::query()->where('endpoint_hash', $hash)->lockForUpdate()->first() ?? $this->current($request, $user) ?? new PushDevice(['user_id' => $user->id]);
            $new = ! $device->exists;
            $device->fill([
                'name' => DeviceName::from($request->userAgent(), (bool) ($subscription['touch'] ?? false)),
                'endpoint' => $subscription['endpoint'],
                'endpoint_hash' => $hash,
                'public_key' => $subscription['keys']['p256dh'],
                'auth_token' => $subscription['keys']['auth'],
                'vapid_key' => $this->settings->keyId(),
                'stopped_at' => null,
                'stopped_because' => null,
                'last_used_at' => now(),
            ])->save();

            $extra = PushDevice::query()->where('user_id', $user->id)->whereKeyNot($device->id)->orderByDesc('last_used_at')->orderByDesc('id')->skip(self::PER_PERSON - 1)->take(100)->pluck('id');
            PushDevice::query()->whereKey($extra)->delete();

            return [$device, $new];
        });

        // What is already waiting is in the bell. Only what comes next is news to this device.
        $this->pushes->catchUp($device);
        Cookie::queue(Cookie::make(self::COOKIE, (string) $device->id, 60 * 24 * 400));

        if ($new) {
            $this->audit->record($user, 'account.push_device_added', ['device' => $device->name]);
        }

        return $device;
    }

    public function remove(PushDevice $device, User $user): void
    {
        $device->delete();
        $this->audit->record($user, 'account.push_device_removed', ['device' => $device->name]);
    }

    /** @return Collection<int, PushDevice> */
    public function for(User $user): Collection
    {
        return PushDevice::query()->where('user_id', $user->id)->active()->orderByDesc('last_used_at')->orderByDesc('id')->get();
    }

    public function used(PushDevice $device): void
    {
        if ($device->last_used_at === null || $device->last_used_at->lt(now()->subHour())) {
            $device->update(['last_used_at' => now()]);
        }
    }

    public function signedOut(Request $request, User $user): void
    {
        $device = $this->current($request, $user);

        // One that already expired stays so: only the browser can put that right.
        if ($device && $device->stopped_at === null) {
            $device->stop(PushDevice::SIGNED_OUT);
        }
    }

    public function signedIn(Request $request, User $user): void
    {
        $device = $this->current($request, $user);

        if ($device?->stopped_because === PushDevice::SIGNED_OUT) {
            $device->update(['stopped_at' => null, 'stopped_because' => null, 'last_used_at' => now()]);
            $this->pushes->catchUp($device);
        }
    }

    /** Ends every device but the one in hand, as a changed password ends every other session. */
    public function removeOthers(User $user, ?PushDevice $except = null): void
    {
        PushDevice::query()->where('user_id', $user->id)->when($except, fn ($query) => $query->whereKeyNot($except->id))->delete();
    }

    /** Devices nobody came back to. */
    public function prune(): int
    {
        return PushDevice::query()->where('stopped_at', '<', now()->subDays(self::KEEP_STOPPED_DAYS))->delete()
            + PushDevice::query()->where('vapid_key', '!=', $this->settings->keyId())->where('updated_at', '<', now()->subDays(self::KEEP_STOPPED_DAYS))->delete();
    }
}
