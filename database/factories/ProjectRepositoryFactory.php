<?php

namespace Database\Factories;

use App\Models\GitHubInstallation;
use App\Models\Project;
use App\Models\ProjectRepository;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProjectRepository> */
class ProjectRepositoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'github_installation_id' => GitHubInstallation::factory(),
            'github_repository_id' => fake()->unique()->numberBetween(1000, 9_999_999),
            'full_name' => fake()->userName().'/'.fake()->slug(2),
            'default_branch' => 'main',
            'private' => true,
        ];
    }
}
