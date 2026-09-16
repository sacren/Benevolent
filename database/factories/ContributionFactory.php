<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Contribution;
use App\Models\Contributor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contribution>
 */
class ContributionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An amount under the itemization threshold, received inside the 2026 House
     * cycle (2024-11-06 to 2026-11-03), so a test that cares about either side
     * of a boundary states its own values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contributor_id' => Contributor::factory(),
            'amount_cents' => fake()->numberBetween(500, 15000),
            'received_on' => fake()->dateTimeBetween('2025-01-01', '2026-10-31')->format('Y-m-d'),
        ];
    }
}
