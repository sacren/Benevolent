<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\ReportFiling;
use Illuminate\Support\Facades\Schema;

/*
 * What the fourth donations slice stores of a report filing (D-116), and what
 * the database refuses.
 *
 * A filing holds the report's type, its close of books and its filing date,
 * and nothing else: it names no person. Which contributions it covers is
 * computed from the close-of-books dates (App\Donations\RecordRetention), so
 * two filings with one close of books would make coverage ambiguous, and the
 * database refuses the second. Nothing here is legal advice.
 */

test('a report filing holds its type, its close of books and its filing date, and nothing else', function (): void {
    // Exhaustive, as for contributors: a column added later without thinking
    // is the one that would put a person here.
    expect(Schema::getColumnListing('report_filings'))->toBe([
        'id',
        'report_type',
        'close_of_books',
        'filed_on',
        'created_at',
        'updated_at',
    ]);
});

test('a second filing with the same close of books is refused by the database, and one a day later is kept', function (): void {
    ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);

    $refusal = refusalFrom(fn () => ReportFiling::factory()->create([
        'report_type' => ReportType::PreElection,
        'close_of_books' => '2026-03-31',
        'filed_on' => '2026-04-20',
    ]));

    // 23505, unique_violation.
    expect($refusal?->getCode())->toBe('23505')
        ->and(ReportFiling::query()->count())->toBe(1);

    ReportFiling::factory()->create(['close_of_books' => '2026-04-01', 'filed_on' => '2026-04-20']);

    expect(ReportFiling::query()->count())->toBe(2);
});

test('a report filing keeps its type as the enum and its dates as dates', function (): void {
    $filing = ReportFiling::factory()->create([
        'report_type' => ReportType::YearEnd,
        'close_of_books' => '2025-12-31',
        'filed_on' => '2026-01-31',
    ]);

    $fresh = $filing->fresh();

    expect($fresh->report_type)->toBe(ReportType::YearEnd)
        ->and($fresh->close_of_books->toDateString())->toBe('2025-12-31')
        ->and($fresh->filed_on->toDateString())->toBe('2026-01-31');
});
