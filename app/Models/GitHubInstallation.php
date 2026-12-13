<?php

namespace App\Models;

use Database\Factories\GitHubInstallationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['organisation_id', 'installation_id', 'account_login', 'account_type', 'connected_by'])]
class GitHubInstallation extends Model
{
    /** @use HasFactory<GitHubInstallationFactory> */
    use HasFactory;

    protected $table = 'github_installations';

    protected function casts(): array
    {
        return ['installation_id' => 'integer'];
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** @return HasMany<ProjectRepository, $this> */
    public function repositories(): HasMany
    {
        return $this->hasMany(ProjectRepository::class, 'github_installation_id');
    }
}
