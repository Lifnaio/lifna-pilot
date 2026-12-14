<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * The Pilot Forge app on one Jira site, and the app token Forge last handed over. Forge sends a fresh token at least
 * hourly; Pilot can't ask for one, so a token past its expiry means the app was removed or Forge stopped calling.
 */
#[Fillable(['cloud_id', 'installation_id', 'system_token', 'token_expires_at'])]
#[Hidden(['system_token'])]
class JiraAppInstallation extends Model
{
    protected function casts(): array
    {
        return [
            'system_token' => 'encrypted',
            'token_expires_at' => 'datetime',
        ];
    }

    public function isWorking(): bool
    {
        return $this->token_expires_at->isAfter(now()->addMinute());
    }
}
