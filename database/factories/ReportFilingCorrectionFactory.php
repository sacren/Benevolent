<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Donations\ReportType;
use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportFilingCorrection>
 */
class ReportFilingCorrectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A row on its own, for a test of what the table refuses. A test of what a
     * correction does asks ReportFiling::correct(), which also moves the
     * filing.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_filing_id' => ReportFiling::factory(),
            'report_type' => ReportType::AprilQuarterly,
            'close_of_books' => '2026-03-31',
            'filed_on' => '2026-04-05',
        ];
    }
}
