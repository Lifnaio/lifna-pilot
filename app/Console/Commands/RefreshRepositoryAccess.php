<?php

namespace App\Console\Commands;

use App\Models\Organisation;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Console\Command;

class RefreshRepositoryAccess extends Command
{
    protected $signature = 'pilot:refresh-repository-access';

    protected $description = 'Ask GitHub and GitLab who can read each repository, for teams that follow their permissions';

    public function handle(RepositoryAccess $access): int
    {
        $count = 0;
        foreach (Organisation::query()->where('repository_access', RepositoryAccess::MODE_PROVIDER)->cursor() as $organisation) {
            $count += $access->refresh($organisation);
        }

        $this->info("{$count} repositories checked.");

        return self::SUCCESS;
    }
}
