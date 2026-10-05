<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Contributor;
use App\Models\ContributorAnswer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContributorAnswer>
 */
class ContributorAnswerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A complete answer from a contributor who gave neither disclosure, so a
     * test that cares about the date or a missing field states its own.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contributor_id' => Contributor::factory()->state(['occupation' => null, 'employer' => null]),
            'received_on' => '2026-03-15',
            'declined' => false,
            'occupation' => fake()->jobTitle(),
            'employer' => fake()->company(),
        ];
    }

    /**
     * The donor refused, which supplies nothing.
     */
    public function declined(): static
    {
        return $this->state(['declined' => true, 'occupation' => null, 'employer' => null]);
    }
}
