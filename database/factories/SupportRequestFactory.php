<?php

namespace Database\Factories;

use App\Models\Organisation;
use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupportRequest> */
class SupportRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organisation_id' => Organisation::factory(),
            'user_id' => User::factory(),
            'topic' => 'question',
            'subject' => fake()->sentence(4),
            'body' => fake()->paragraph(),
            'emailed_at' => now(),
        ];
    }
}
