<?php

namespace Database\Factories;

use App\Models\FeatureRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FeatureRequest> */
class FeatureRequestFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'title' => fake()->sentence(4), 'body' => fake()->paragraph()];
    }
}
