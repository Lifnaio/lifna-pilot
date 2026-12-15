<?php

namespace Database\Factories;

use App\Models\ProjectRepository;
use App\Models\SiteFinding;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SiteFinding> */
class SiteFindingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_repository_id' => ProjectRepository::factory(),
            'organisation_id' => fn (array $attributes) => ProjectRepository::find($attributes['project_repository_id'])->project->organisation_id,
            'rule' => 'memory:app',
            'status' => SiteFinding::STATUS_OPEN,
            'title' => 'Memory is nearly full on app',
            'summary' => 'app.0 used 920 MB of its 1 GB memory for most of the last hour (90%).',
            'evidence' => ['instance' => 'app.0', 'memory_p95_bytes' => 964689920, 'memory_limit_bytes' => 1073741824],
            'environment' => 'main',
            'opened_at' => now(),
            'last_seen_at' => now(),
        ];
    }
}
