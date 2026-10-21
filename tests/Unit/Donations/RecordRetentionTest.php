<?php

declare(strict_types=1);

use App\Donations\RecordRetention;

/*
 * The rule the fourth donations slice computes (D-116, D-118, D-119): which
 * recorded report covers each of a contributor's contributions, how long their
 * records must be kept, and whether they may now be erased.
 *
 * Coverage, from
 * https://www.fec.gov/help-candidates-and-committees/dates-and-deadlines/2026-reporting-dates/2026-quarterly-filers/
 * (read 2026-12-21): "These dates indicate the end of the reporting period. A
 * reporting period always begins the day after the closing date of the last
 * report filed. If the committee is new and has not previously filed a report,
 * the first report must cover all reportable activity that occurred before the
 * committee registered up through the close of books for the first report
 * due." Retention, from
 * https://www.fec.gov/help-candidates-and-committees/keeping-records/ (read
 * 2026-12-21): records are kept "for three years from the filing date of the
 * report to which they relate."
 *
 * The rule discriminates on eight things, and every one has a fixture on each
 * side: the close of books against the day after it (for the first report and
 * a later one); filings in date order against filings typed out of order; the
 * third anniversary of the filing date against the day after; the 29th of
 * February against its two readings; every contribution's report expired
 * against one still kept; every contribution covered against one that no
 * recorded report covers yet; two filings of one close of books in either
 * order; and the filing date against the day of an amended report. Nothing here
 * is legal advice.
 */

/**
 * @return array{close_of_books: string, filed_on: string}
 */
function reportFiling(string $closeOfBooks, string $filedOn): array
{
    return [
        'close_of_books' => $closeOfBooks,
        'filed_on' => $filedOn,
    ];
}

test('a contribution is covered by the first report whose close of books falls on or after its receipt', function (string $receivedOn, ?int $coveredBy): void {
    $filings = [reportFiling('2026-03-31', '2026-04-10'), reportFiling('2026-06-30', '2026-07-12')];

    expect(RecordRetention::of([$receivedOn], $filings, '2026-12-01')['covered_by'])->toBe([$coveredBy]);
})->with([
    // The first report covers everything before its close of books.
    'long before the first close of books' => ['2025-11-02', 0],
    'on the first close of books' => ['2026-03-31', 0],
    'the day after the first close of books' => ['2026-04-01', 1],
    'on the second close of books' => ['2026-06-30', 1],
    'the day after the latest close of books' => ['2026-07-01', null],
]);

test('coverage follows the close-of-books dates, not the order the filings were typed in', function (): void {
    $filings = [reportFiling('2026-06-30', '2026-07-12'), reportFiling('2026-03-31', '2026-04-10')];

    expect(RecordRetention::of(['2026-03-31', '2026-04-01'], $filings, '2026-12-01')['covered_by'])->toBe([1, 0]);
});

test('of two filings that share a close of books, the one filed later covers, in either order', function (array $filings, int $coveredBy): void {
    // Refused of filings that stand, and met by a list asked as it stood
    // before a correction (D-151): the later date keeps the records longer.
    expect(RecordRetention::of(['2026-03-31'], $filings, '2026-12-01'))->toMatchArray([
        'covered_by' => [$coveredBy],
        'kept_through' => '2029-04-20',
    ]);
})->with([
    'the later one first' => [[reportFiling('2026-03-31', '2026-04-20'), reportFiling('2026-03-31', '2026-04-10')], 0],
    'the later one second' => [[reportFiling('2026-03-31', '2026-04-10'), reportFiling('2026-03-31', '2026-04-20')], 1],
]);

test('records are kept through the third anniversary of the filing date and erasable the day after', function (string $today, bool $erasable): void {
    $result = RecordRetention::of(['2026-02-01'], [reportFiling('2026-03-31', '2026-04-10')], $today);

    expect($result)->toBe([
        'covered_by' => [0],
        'kept_through' => '2029-04-10',
        'kept_by' => 0,
        'erasable' => $erasable,
    ]);
})->with([
    'the third anniversary' => ['2029-04-10', false],
    'the day after' => ['2029-04-11', true],
]);

test('a report filed on the 29th of February keeps its records through the 1st of March, the later reading', function (string $today, bool $erasable): void {
    // 2028 is a leap year and 2031 is not, so "three years from" the 29th of
    // February reads as either the 28th of February or the 1st of March. The
    // later reading is taken, so a record is never erased early.
    $result = RecordRetention::of(['2028-01-15'], [reportFiling('2028-01-31', '2028-02-29')], $today);

    expect($result['kept_through'])->toBe('2031-03-01')
        ->and($result['erasable'])->toBe($erasable);
})->with([
    'the 28th of February' => ['2031-02-28', false],
    'the 1st of March' => ['2031-03-01', false],
    'the 2nd of March' => ['2031-03-02', true],
]);

test('the three years run from the latest day a report was filed, an amended one included', function (?string $amendedOn, string $keptThrough): void {
    $filing = [...reportFiling('2026-03-31', '2026-04-10'), 'amended_on' => $amendedOn];

    expect(RecordRetention::of(['2026-02-01'], [$filing], $keptThrough))->toMatchArray(['kept_through' => $keptThrough, 'erasable' => false])
        ->and(RecordRetention::of(['2026-02-01'], [$filing], (new DateTimeImmutable($keptThrough))->modify('+1 day')->format('Y-m-d'))['erasable'])->toBeTrue();
})->with([
    'never amended' => [null, '2029-04-10'],
    // A filing date can be corrected past an amended report's day.
    'amended the day before the filing date' => ['2026-04-09', '2029-04-10'],
    'amended the day after it' => ['2026-04-11', '2029-04-11'],
    'amended on the 29th of February' => ['2028-02-29', '2031-03-01'],
]);

test('of two filings that share a close of books, the one whose latest day is later covers, in either order', function (array $filings, int $coveredBy): void {
    // The one filed first was amended after the other was filed (D-159).
    expect(RecordRetention::of(['2026-03-31'], $filings, '2026-12-01'))->toMatchArray([
        'covered_by' => [$coveredBy],
        'kept_through' => '2029-06-01',
    ]);
})->with([
    'the amended one first' => [[[...reportFiling('2026-03-31', '2026-04-10'), 'amended_on' => '2026-06-01'], reportFiling('2026-03-31', '2026-04-20')], 0],
    'the amended one second' => [[reportFiling('2026-03-31', '2026-04-20'), [...reportFiling('2026-03-31', '2026-04-10'), 'amended_on' => '2026-06-01']], 1],
]);

test('a contributor is kept until the latest of their reports expires', function (string $today, bool $erasable): void {
    $filings = [reportFiling('2026-03-31', '2026-04-10'), reportFiling('2026-06-30', '2026-07-12')];

    $result = RecordRetention::of(['2026-02-01', '2026-05-01'], $filings, $today);

    expect($result)->toBe([
        'covered_by' => [0, 1],
        'kept_through' => '2029-07-12',
        'kept_by' => 1,
        'erasable' => $erasable,
    ]);
})->with([
    'the earlier report expired, the later one kept' => ['2029-04-20', false],
    'both expired' => ['2029-07-13', true],
]);

test('a contributor with a contribution no recorded report covers is never erasable', function (): void {
    $filings = [reportFiling('2026-03-31', '2026-04-10')];

    $result = RecordRetention::of(['2026-02-01', '2026-08-01'], $filings, '2040-01-01');

    expect($result)->toBe([
        'covered_by' => [0, null],
        'kept_through' => '2029-04-10',
        'kept_by' => 0,
        'erasable' => false,
    ]);
});

test('with no report recorded, nothing is covered and nothing is erasable', function (): void {
    expect(RecordRetention::of(['2026-02-01'], [], '2040-01-01'))->toBe([
        'covered_by' => [null],
        'kept_through' => null,
        'kept_by' => null,
        'erasable' => false,
    ]);
});

test('a contributor with no contributions holds no record of a receipt, so nothing keeps them', function (): void {
    expect(RecordRetention::of([], [reportFiling('2026-03-31', '2026-04-10')], '2026-12-01'))->toBe([
        'covered_by' => [],
        'kept_through' => null,
        'kept_by' => null,
        'erasable' => true,
    ]);
});
