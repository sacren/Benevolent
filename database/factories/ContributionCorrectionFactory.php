<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Contribution;
use App\Models\ContributionCorrection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContributionCorrection>
 */
class ContributionCorrectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A row on its own, for a test of what the table refuses. A test of what a
     * correction does asks Contribution::correct(), which also moves the
     * contribution.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contribution_id' => Contribution::factory(),
            'amount_cents' => 2500,
            'received_on' => '2026-03-01',
        ];
    }
}
