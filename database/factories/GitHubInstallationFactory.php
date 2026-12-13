<?php

namespace Database\Factories;

use App\Models\GitHubInstallation;
use App\Models\Organisation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GitHubInstallation> */
class GitHubInstallationFactory extends Factory
{
    protected $model = GitHubInstallation::class;

    public function definition(): array
    {
        return [
            'organisation_id' => Organisation::factory(),
            'installation_id' => fake()->unique()->numberBetween(1000, 9_999_999),
            'account_login' => fake()->userName(),
            'account_type' => 'Organization',
        ];
    }
}
