<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Donations\ReportType;
use App\Models\ReportFiling;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportFiling>
 */
class ReportFilingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The 2026 April quarterly report, closing 2026-03-31 and filed on its due
     * date, so a test that cares about coverage or a date states its own.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_type' => ReportType::AprilQuarterly,
            'close_of_books' => '2026-03-31',
            'filed_on' => '2026-04-15',
        ];
    }
}
