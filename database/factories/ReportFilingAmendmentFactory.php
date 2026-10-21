<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReportFiling;
use App\Models\ReportFilingAmendment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportFilingAmendment>
 */
class ReportFilingAmendmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A row on its own, for a test of what the table refuses. A test of what
     * an amended report does asks ReportFiling::amend().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_filing_id' => ReportFiling::factory(),
            'filed_on' => '2026-05-20',
        ];
    }
}
