<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Contributor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contributor>
 */
class ContributorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A source who answered every disclosure. The mailing address is a
     * generated US-shaped address (en_US), never a real person's (Phase 11 §3),
     * put on one line because the locale's `address()` spans two.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'mailing_address' => str_replace("\n", ', ', fake()->address()),
            'employer' => fake()->company(),
            'occupation' => fake()->jobTitle(),
        ];
    }
}
