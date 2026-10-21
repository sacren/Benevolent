<?php

declare(strict_types=1);

use App\Models\ReportFiling;
use App\Models\ReportFilingAmendment;
use Illuminate\Support\Facades\Schema;

/*
 * What the eighth donations slice stores when an owner records that a report
 * already recorded was filed again to amend it (D-156, D-158): the day, on a
 * record of its own, with the filing's three values as they were.
 */

beforeEach(function (): void {
    $this->filing = ReportFiling::factory()->create(['close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15']);
    $this->other = ReportFiling::factory()->create(['close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15']);
    $this->days = fn (ReportFiling $filing): array => $filing->fresh()->amendments
        ->map(fn (ReportFilingAmendment $amendment): string => $amendment->filed_on->format('Y-m-d'))->all();
});

test('an amended report holds its filing and the day it was filed, and nothing else', function (): void {
    // Exhaustive: no owner, and no free text, which would be a new home of a
    // person.
    expect(Schema::getColumnListing('report_filing_amendments'))->toBe([
        'id',
        'report_filing_id',
        'filed_on',
        'created_at',
        'updated_at',
    ]);
});

test('three amended reports are all held beside a filing that does not change', function (): void {
    // Recorded with the latest in the middle, so neither the last recorded
    // nor the first stands in for the latest.
    expect($this->filing->lastAmendedOn())->toBeNull();

    // Asked of the instance that writes them, after each.
    foreach (['2025-05-20' => '2025-05-20', '2027-04-10' => '2027-04-10', '2026-01-15' => '2027-04-10'] as $day => $latest) {
        expect($this->filing->amend($day))->toBeTrue()
            ->and($this->filing->lastAmendedOn())->toBe($latest);
    }

    expect($this->filing->fresh()->typed())->toBe(['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15'])
        ->and($this->filing->fresh()->corrections)->toBeEmpty()
        ->and(($this->days)($this->filing))->toBe(['2025-05-20', '2026-01-15', '2027-04-10'])
        ->and($this->filing->fresh()->lastAmendedOn())->toBe('2027-04-10')
        ->and(($this->days)($this->other))->toBe([])
        ->and($this->other->lastAmendedOn())->toBeNull();
});

test('an amended report filed on the day of its filing is held', function (): void {
    expect($this->filing->amend('2025-04-15'))->toBeTrue()
        ->and(($this->days)($this->filing))->toBe(['2025-04-15']);
});

test('the same day twice for one filing is held once, and another filing may have that day', function (): void {
    // Each holds the filing as it was before either acted, as a form sent
    // twice does.
    $one = ReportFiling::query()->with('amendments')->findOrFail($this->filing->getKey());
    $two = ReportFiling::query()->with('amendments')->findOrFail($this->filing->getKey());

    expect($one->amend('2025-08-20'))->toBeTrue()
        ->and($two->amend('2025-08-20'))->toBeFalse()
        ->and(($this->days)($this->filing))->toBe(['2025-08-20'])
        ->and($this->other->amend('2025-08-20'))->toBeTrue()
        ->and(($this->days)($this->other))->toBe(['2025-08-20']);
});

test('the database refuses the same day twice for one filing', function (): void {
    ReportFilingAmendment::factory()->for($this->filing, 'filing')->create(['filed_on' => '2025-08-20']);

    // 23505, unique_violation.
    expect(refusalFrom(fn () => ReportFilingAmendment::factory()->for($this->filing, 'filing')->create(['filed_on' => '2025-08-20']))?->getCode())->toBe('23505');
});

test('an amended filing cannot be deleted from under its amended reports', function (): void {
    $amendment = ReportFilingAmendment::factory()->for($this->filing, 'filing')->create();

    // 23001, restrict_violation, as for a corrected filing.
    expect(refusalFrom(fn () => $this->filing->delete())?->getCode())->toBe('23001');
    $this->assertModelExists($amendment);
});
