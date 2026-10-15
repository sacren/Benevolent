<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;
use Illuminate\Support\Facades\Schema;

/*
 * What the seventh donations slice stores when an owner puts right a report
 * filing's type, close of books or filing date (D-150), and what refuses a
 * change made any other way.
 *
 * The filing's own columns hold the right values and each correction holds the
 * three it replaced, so the first typed values survive only if every change
 * goes through ReportFiling::correct().
 */

beforeEach(function (): void {
    $this->filing = ReportFiling::factory()->create([
        'report_type' => ReportType::AprilQuarterly,
        'close_of_books' => '2026-03-31',
        'filed_on' => '2026-04-15',
    ]);
    $this->asTyped = ['report_type' => 'april_quarterly', 'close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15'];
    $this->kept = fn (): array => ReportFilingCorrection::query()->orderBy('id')->get()
        ->map(fn (ReportFilingCorrection $correction): array => $correction->typed())->all();
});

test('a filing correction holds its filing and the three values it replaced, and nothing else', function (): void {
    // Exhaustive: no owner, and no free text, which would be a new home of a
    // person.
    expect(Schema::getColumnListing('report_filing_corrections'))->toBe([
        'id',
        'report_filing_id',
        'report_type',
        'close_of_books',
        'filed_on',
        'created_at',
        'updated_at',
    ]);
});

test('each of the three values is put right alone, and all three it replaced are kept', function (array $right): void {
    $other = ReportFiling::factory()->create(['close_of_books' => '2026-06-30', 'filed_on' => '2026-07-15']);
    $right = [...$this->asTyped, ...$right];

    expect($this->filing->correct(ReportType::from($right['report_type']), $right['close_of_books'], $right['filed_on']))->toBeTrue();

    expect($this->filing->fresh()?->typed())->toBe($right)
        ->and(($this->kept)())->toBe([$this->asTyped])
        ->and(ReportFilingCorrection::query()->sole()->report_filing_id)->toBe($this->filing->getKey())
        ->and($other->fresh()?->typed())->toBe(['report_type' => 'april_quarterly', 'close_of_books' => '2026-06-30', 'filed_on' => '2026-07-15']);
})->with([
    'the type' => [['report_type' => 'pre_election']],
    'the close of books' => [['close_of_books' => '2026-03-30']],
    'the filing date' => [['filed_on' => '2026-04-14']],
]);

test('a filing corrected twice keeps the first and the middle values, each with its day', function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $this->filing->correct(ReportType::AprilQuarterly, '2026-03-31', '2026-05-20');
    $this->travelTo('2026-06-20 12:00:00');
    $this->filing->correct(ReportType::PreElection, '2026-03-30', '2026-04-14');

    expect($this->filing->fresh()?->typed())->toBe(['report_type' => 'pre_election', 'close_of_books' => '2026-03-30', 'filed_on' => '2026-04-14'])
        ->and(($this->kept)())->toBe([$this->asTyped, [...$this->asTyped, 'filed_on' => '2026-05-20']])
        ->and($this->filing->corrections->map(fn (ReportFilingCorrection $correction): string => $correction->correctedOn())->all())
        ->toBe(['2026-06-15', '2026-06-20']);
});

test('the same three values again are no correction, and keep nothing', function (): void {
    expect($this->filing->correct(ReportType::AprilQuarterly, '2026-03-31', '2026-04-15'))->toBeFalse()
        ->and(ReportFilingCorrection::query()->count())->toBe(0);
});

test('two owners correcting the same filing leave both earlier values', function (): void {
    // Each holds the row as it was before either acted, as two open forms do.
    $one = ReportFiling::query()->findOrFail($this->filing->getKey());
    $two = ReportFiling::query()->findOrFail($this->filing->getKey());

    expect($one->correct(ReportType::AprilQuarterly, '2026-03-31', '2026-04-20'))->toBeTrue()
        ->and($two->correct(ReportType::AprilQuarterly, '2026-03-31', '2026-04-10'))->toBeTrue()
        ->and($this->filing->fresh()?->filed_on->format('Y-m-d'))->toBe('2026-04-10')
        ->and(array_column(($this->kept)(), 'filed_on'))->toBe(['2026-04-15', '2026-04-20']);
});

test('a filing changed around the one writer is refused, and nothing changes', function (array $change): void {
    expect(fn () => $this->filing->update($change))->toThrow(LogicException::class, 'ReportFiling::correct()');

    expect($this->filing->fresh()?->typed())->toBe($this->asTyped)
        ->and(ReportFilingCorrection::query()->count())->toBe(0);

    // The same change through the writer goes through, so the refusal above
    // was the path's and not the value's.
    $right = [...$this->asTyped, ...$change];
    expect($this->filing->refresh()->correct(ReportType::from($right['report_type']), $right['close_of_books'], $right['filed_on']))->toBeTrue()
        ->and(ReportFilingCorrection::query()->count())->toBe(1);

    // And a correction does not leave the door open behind it.
    expect(fn () => $this->filing->update(['filed_on' => '2026-05-01']))->toThrow(LogicException::class);
})->with([
    'the type' => [['report_type' => 'pre_election']],
    'the close of books' => [['close_of_books' => '2026-03-30']],
    'the filing date' => [['filed_on' => '2026-04-14']],
]);

test('a corrected filing cannot be deleted from under its corrections', function (): void {
    $correction = ReportFilingCorrection::factory()->for($this->filing, 'filing')->create();

    $refusal = refusalFrom(fn () => $this->filing->delete());

    // 23001, restrict_violation, as for a corrected contribution.
    expect($refusal?->getCode())->toBe('23001');
    $this->assertModelExists($correction);
});
