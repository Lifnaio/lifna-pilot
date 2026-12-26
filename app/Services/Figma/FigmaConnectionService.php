<?php

namespace App\Services\Figma;

use App\Models\FigmaConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Each person's own Figma sign-in. It belongs to them rather than a team, and is recorded in the team they were using. */
class FigmaConnectionService
{
    public function __construct(private readonly FigmaClient $figma, private readonly AuditLogger $audit) {}

    public function for(?User $user): ?FigmaConnection
    {
        return $user ? FigmaConnection::query()->where('user_id', $user->id)->first() : null;
    }

    public function complete(Organisation $organisation, User $user, string $code, string $verifier): FigmaConnection
    {
        $tokens = $this->figma->exchangeCode($code, $verifier);
        $name = $this->figma->accountName($tokens['access_token']);

        return DB::transaction(function () use ($organisation, $user, $tokens, $name): FigmaConnection {
            // Removed first, so the page says when this sign-in was made and a pause from the last one doesn't carry over.
            FigmaConnection::query()->where('user_id', $user->id)->delete();
            $connection = FigmaConnection::query()->create([
                'user_id' => $user->id,
                'figma_user_id' => $tokens['user_id'],
                'name' => mb_substr($name, 0, 255),
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_at' => now()->addSeconds($tokens['expires_in']),
            ]);
            $this->audit->record($organisation, $user, 'figma.account_connected');

            return $connection;
        });
    }

    public function disconnect(Organisation $organisation, User $user): void
    {
        if (FigmaConnection::query()->where('user_id', $user->id)->delete()) {
            $this->audit->record($organisation, $user, 'figma.account_disconnected');
        }
    }

    /** Figma no longer accepts this sign-in, so nothing is gained by keeping it, and the pages offer to connect again. */
    public function ended(FigmaConnection $connection): void
    {
        $connection->delete();
    }
}
