<?php

namespace Database\Factories;

use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Project> */
class ProjectFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'organisation_id' => Organisation::factory(),
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
        ];
    }
}
