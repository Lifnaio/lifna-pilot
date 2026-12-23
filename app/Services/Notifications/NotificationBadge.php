<?php

namespace App\Services\Notifications;

use App\Models\Organisation;
use App\Models\User;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\TaskWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The number on the installed app's icon: the tasks in the bell, in every team the person hasn't muted. It is worked
 * out from the tasks each time and never counted up or down, so it is right however many devices and people act at once.
 */
class NotificationBadge
{
    public function __construct(private readonly TaskWorkspace $workspace) {}

    /**
     * The count now, with a version that goes up whenever it changes. Browsers keep the newest version they have seen,
     * so messages may arrive in any order. The stream names this row: a new one means "start again".
     *
     * @return array{stream: string, version: int, count: int}
     */
    public function current(User $user): array
    {
        DB::table('notification_badges')->insertOrIgnore(['user_id' => $user->id, 'stream' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::transaction(function () use ($user) {
            // Locked before counting, so of two counts taken at once the later version is always the later count. It is
            // an update because SQLite has no row locks: a transaction that starts by reading there fails if it later writes.
            DB::table('notification_badges')->where('user_id', $user->id)->update(['updated_at' => now()]);
            $badge = DB::table('notification_badges')->where('user_id', $user->id)->first();
            // Their switches as they are now, which may have changed since the caller loaded them.
            $count = ($now = $user->fresh()) ? $this->count($now) : 0;
            $version = (int) $badge->version;

            if ($count !== (int) $badge->count) {
                DB::table('notification_badges')->where('user_id', $user->id)->update(['count' => $count, 'version' => ++$version]);
            }

            return ['stream' => $badge->stream, 'version' => $version, 'count' => $count];
        });
    }

    private function count(User $user): int
    {
        if (! $user->app_badge || ! self::mayHear($user)) {
            return 0;
        }

        return RepositoryAccess::asViewer($user, fn () => $user->organisations()->wherePivot('push_muted', false)->get()
            ->sum(fn (Organisation $organisation) => $this->workspace->items($user, $organisation, TaskWorkspace::FEEDBACK)->count()));
    }

    /** Whether Pilot would let this person in at all: it can't tell someone on a lock screen what it wouldn't on a page. */
    public static function mayHear(User $user): bool
    {
        return ! $user->isBlocked() && ! $user->isErased()
            && ($user->hasEnabledTwoFactorAuthentication() || $user->teamRequiringTwoFactor() === null);
    }
}
