<?php

declare(strict_types=1);

use App\Donations\RecordedFilings;
use App\Donations\ReportType;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * What a corrected report filing does to every rule that reads one.
 *
 * Donors' records are kept for the longest that the list of filings, as it
 * ever stood, would require (D-151), so no correction, right or wrong, makes
 * them erasable sooner. The two other rules read the corrected values alone
 * (D-153). App\Donations\RecordRetention's own boundaries are its unit test's.
 *
 * Every fixture is one on which the first value, the corrected one or a middle
 * one alone gives another answer. Nothing here is legal advice.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-01 12:00:00');
    $this->owner = User::factory()->owner()->create();
    $this->donor = Contributor::factory()->create(['employer' => null, 'occupation' => null]);
    $this->gift = fn (string $receivedOn, ?Contributor $donor = null, int $cents = 5000): Contribution => Contribution::factory()
        ->for($donor ?? $this->donor)->create(['amount_cents' => $cents, 'received_on' => $receivedOn]);
    $this->file = fn (ReportType $type, string $closeOfBooks, string $filedOn): ReportFiling => ReportFiling::factory()
        ->create(['report_type' => $type, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn]);
    $this->retention = fn (?Contributor $donor = null): array => ($donor ?? $this->donor)->fresh()->retention(
        new RecordedFilings(array_values(ReportFiling::query()->with('corrections')->get()->all())),
        now()->format('Y-m-d'),
    );
    $this->erase = fn () => $this->actingAs($this->owner)->delete($this->campaignUrl('contributors/'.$this->donor->getKey()));
    $this->listed = fn (): array => $this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions.0');
});

test('records are kept through the longest the filings ever required, and erasable the day after', function (string $receivedOn, array $typed, array $right, string $keptThrough, string $dayAfter, ?array $earlier): void {
    ($this->gift)($receivedOn);
    // A donor another report covers, whom the correction does not move.
    $other = Contributor::factory()->create();
    ($this->gift)('2025-08-02', $other);
    $filing = ($this->file)(...$typed);
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');
    ($this->file)(ReportType::OctoberQuarterly, '2025-09-30', '2025-10-15');
    $others = ($this->retention)($other);

    $filing->correct(...$right);

    expect(($this->retention)()['kept_through'])->toBe($keptThrough)
        ->and(($this->retention)()['earlier_filing'])->toBe($earlier === null ? null : [
            'report_type' => 'april_quarterly', ...$earlier, 'corrected_on' => '2026-12-01', 'covered' => true,
        ])
        ->and(($this->retention)($other))->toBe($others)
        ->and($others['kept_through'])->toBe('2028-10-15');

    // The page and the erasure read the same answer.
    $listed = $this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions');
    expect(collect($listed)->firstWhere('contributor.id', $this->donor->getKey())['contributor']['retention']['kept_through'])->toBe($keptThrough);
    $this->travelTo($keptThrough.' 23:59:00');
    ($this->erase)()->assertInvalid(['contributor' => "These records are kept through $keptThrough"]);
    $this->assertModelExists($this->donor);

    $this->travelTo($dayAfter.' 00:01:00');
    ($this->erase)()->assertSessionHasNoErrors();
    $this->assertModelMissing($this->donor);
})->with([
    'a filing date typed early' => [
        '2025-03-02', [ReportType::AprilQuarterly, '2025-03-31', '2025-04-05'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2028-04-15', '2028-04-16', null,
    ],
    // The one that decides D-151: the corrected values alone would let this
    // donor go on 2028-04-01.
    'a right filing date wrongly moved earlier' => [
        '2025-03-02', [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-03-31'],
        '2028-04-15', '2028-04-16', ['close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15'],
    ],
    'a filing date typed a year late' => [
        '2025-03-02', [ReportType::AprilQuarterly, '2025-03-31', '2026-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2029-04-15', '2029-04-16', ['close_of_books' => '2025-03-31', 'filed_on' => '2026-04-15'],
    ],
    'a close of books typed late, the gift the day after the right one' => [
        '2025-04-01', [ReportType::AprilQuarterly, '2025-04-13', '2025-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2028-07-15', '2028-07-16', null,
    ],
    'a close of books typed late, the gift on the right one' => [
        '2025-03-31', [ReportType::AprilQuarterly, '2025-04-13', '2025-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2028-04-15', '2028-04-16', null,
    ],
    'a close of books typed early, the gift the day after it' => [
        '2025-03-14', [ReportType::AprilQuarterly, '2025-03-13', '2025-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2028-07-15', '2028-07-16', ['close_of_books' => '2025-03-13', 'filed_on' => '2025-04-15'],
    ],
    'a close of books typed early, the gift on it' => [
        '2025-03-13', [ReportType::AprilQuarterly, '2025-03-13', '2025-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2028-04-15', '2028-04-16', null,
    ],
    'a type typed wrong, which no rule reads' => [
        '2025-03-02', [ReportType::PreElection, '2025-03-31', '2025-04-15'], [ReportType::AprilQuarterly, '2025-03-31', '2025-04-15'],
        '2028-04-15', '2028-04-16', null,
    ],
]);

test('a value that was neither the first typed nor the one that stands keeps the records too', function (): void {
    ($this->gift)('2025-03-02');
    $filing = ($this->file)(ReportType::PreElection, '2025-03-31', '2025-04-05');
    $filing->correct(ReportType::PreElection, '2025-03-31', '2025-05-20');
    $this->travelTo('2026-12-05 12:00:00');
    $filing->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    // The filing that sets the day is given with the dates that set it, and
    // named by the type that stands.
    expect(($this->retention)())->toMatchArray([
        'kept_through' => '2028-05-20',
        'kept_by' => ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-05-20'],
        'earlier_filing' => ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-05-20', 'corrected_on' => '2026-12-05', 'covered' => true],
    ]);

    $this->travelTo('2028-05-20 12:00:00');
    ($this->erase)()->assertInvalid(['contributor' => 'These records are kept through 2028-05-20, because a report filing was recorded as closing 2025-03-31 and filed 2025-05-20 until it was corrected 2026-12-05.']);
});

test('each value between the first typed and the one that stands is asked, not only the last', function (): void {
    ($this->gift)('2025-03-02');
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    foreach (['2025-05-20', '2025-04-10', '2025-04-15'] as $filedOn) {
        $filing->correct(ReportType::AprilQuarterly, '2025-03-31', $filedOn);
    }

    expect(($this->retention)()['kept_through'])->toBe('2028-05-20');
});

test('only lists of filings that stood are asked, never a mix of two that did not stand together', function (): void {
    // April's early close of books and July's later filing date were never on
    // the list at once: together they would keep this donor through 2028-09-01.
    ($this->gift)('2025-03-20');
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-13', '2025-04-15');
    $july = ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    $april->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $july->correct(ReportType::JulyQuarterly, '2025-06-30', '2025-09-01');

    expect(($this->retention)())->toMatchArray([
        'kept_through' => '2028-07-15',
        'kept_by' => ['report_type' => 'july_quarterly', 'close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15'],
        'earlier_filing' => ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-13', 'filed_on' => '2025-04-15', 'corrected_on' => '2026-12-01', 'covered' => true],
    ]);
});

test('an earlier close of books that left a contribution uncovered keeps the records until a later report is recorded', function (): void {
    ($this->gift)('2025-03-31');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-13', '2025-04-15')->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $earlier = ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-13', 'filed_on' => '2025-04-15', 'corrected_on' => '2026-12-01'];

    $this->travelTo('2030-01-01 12:00:00');

    // The report as it stands covers it, so the day it alone would set shows.
    expect(($this->retention)())->toMatchArray(['kept_through' => '2028-04-15', 'erasable' => false, 'earlier_filing' => [...$earlier, 'covered' => false]]);
    ($this->erase)()->assertInvalid(['contributor' => 'A report filing was recorded as closing 2025-03-13 until it was corrected 2026-12-01, which left a contribution from this contributor covered by no recorded report. These records are kept until a later report is recorded.']);
    $this->assertModelExists($this->donor);

    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    expect(($this->retention)())->toMatchArray(['kept_through' => '2028-07-15', 'erasable' => true, 'earlier_filing' => [...$earlier, 'covered' => true]]);
});

test('a contribution no report covers as the list stands is what keeps the records, and no earlier value is named', function (): void {
    ($this->gift)('2025-03-02');
    ($this->gift)('2025-08-02');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2026-04-15')->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    expect(($this->retention)())->toMatchArray(['kept_through' => '2028-04-15', 'erasable' => false, 'uncovered' => true, 'earlier_filing' => null]);
    ($this->erase)()->assertInvalid(['contributor' => 'A contribution from this contributor is not yet covered by a recorded report.']);
});

test('another filing that takes the close of books a corrected one had does not shorten what either required', function (string $filedOn, string $keptThrough, bool $earlier): void {
    // July's close of books typed on April's row, put right, then July
    // recorded. Asked of the list as it stood, the two share a close of books.
    ($this->gift)('2025-06-20');
    ($this->file)(ReportType::AprilQuarterly, '2025-06-30', '2025-07-20')->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-07-20');
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', $filedOn);

    expect(($this->retention)()['kept_through'])->toBe($keptThrough)
        ->and(($this->retention)()['earlier_filing'] !== null)->toBe($earlier);
})->with([
    'filed before the corrected one' => ['2025-07-15', '2028-07-20', true],
    'filed after it' => ['2025-08-01', '2028-08-01', false],
]);

test('a corrected contribution and a corrected filing are asked together, and both are named', function (): void {
    // Kept through 2028-08-20 only by the date and the filing first typed.
    $gift = ($this->gift)('2025-06-20');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $gift->correct($gift->amount_cents, '2025-03-02');
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-08-20')->correct(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    expect(($this->retention)())->toMatchArray([
        'kept_through' => '2028-08-20',
        'earlier_date' => ['received_on' => '2025-06-20', 'covered' => true],
        'earlier_filing' => ['report_type' => 'july_quarterly', 'close_of_books' => '2025-06-30', 'filed_on' => '2025-08-20', 'corrected_on' => '2026-12-01', 'covered' => true],
    ]);
});

test('an earlier date is asked of the filings that stand when only an earlier filing left it uncovered', function (string $closeOfBooks, ?array $earlierDate): void {
    // Typed April 1 and right March 2, with the only report that covered it
    // once recorded as closing in March. Never called uncovered: the filings
    // that stand cover both dates.
    $gift = ($this->gift)('2025-04-01');
    $gift->correct($gift->amount_cents, '2025-03-02');
    ($this->file)(ReportType::AprilQuarterly, $closeOfBooks, '2025-04-15');
    ($this->file)(ReportType::JulyQuarterly, '2025-03-14', '2025-07-15')->correct(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    expect(($this->retention)())->toMatchArray([
        'kept_through' => '2028-07-15',
        'erasable' => false,
        'earlier_date' => $earlierDate,
        'earlier_filing' => ['report_type' => 'july_quarterly', 'close_of_books' => '2025-03-14', 'filed_on' => '2025-07-15', 'corrected_on' => '2026-12-01', 'covered' => false],
    ]);
})->with([
    // April's report covers the right date, so the earlier one sets the day.
    'the earlier date sets the day' => ['2025-03-31', ['received_on' => '2025-04-01', 'covered' => true]],
    // July's covers both.
    'it does not' => ['2025-03-01', null],
]);

test('information is late against the corrected filing date (D-153)', function (string $from, string $to, bool $before): void {
    ($this->gift)('2026-03-02', null, 25000);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-04-20']);
    $filing = ($this->file)(ReportType::AprilQuarterly, '2026-03-31', $from);
    $line = fn (string $filedOn): array => ['report_type' => 'april_quarterly', 'filed_on' => $filedOn, 'arrived_on' => ['2026-04-20'], 'amended_on' => []];

    expect(($this->listed)()['filed_before_answer'])->toBe($before ? $line($from) : null);

    $filing->correct(ReportType::AprilQuarterly, '2026-03-31', $to);

    expect(($this->listed)()['filed_before_answer'])->toBe($before ? null : $line($to));
})->with([
    'into lateness' => ['2026-04-20', '2026-04-19', false],
    'out of it' => ['2026-04-19', '2026-04-20', true],
]);

test('a report is filed before a contribution\'s correction by its corrected filing date (D-153)', function (string $from, string $to, bool $before): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2026-03-31', $from);
    $gift = ($this->gift)('2026-03-02');
    $this->travelTo('2026-04-22 12:00:00');
    $gift->correct(6000, '2026-03-02');
    $this->travelTo('2026-12-01 12:00:00');
    $line = fn (string $filedOn): array => ['corrected_on' => '2026-04-22', 'reports' => [['report_type' => 'april_quarterly', 'filed_on' => $filedOn, 'amended_on' => []]]];

    expect(($this->listed)()['filed_before_correction'])->toBe($before ? $line($from) : null);

    $filing->correct(ReportType::AprilQuarterly, '2026-03-31', $to);

    expect(($this->listed)()['filed_before_correction'])->toBe($before ? null : $line($to));
})->with([
    'onto the list' => ['2026-04-22', '2026-04-21', false],
    'off it' => ['2026-04-21', '2026-04-22', true],
]);

test('the contributions list runs no more queries for more corrected filings', function (): void {
    $queries = function (): int {
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        ($this->listed)();

        return count(DB::connection('tenant')->getQueryLog());
    };
    ($this->gift)('2025-03-02');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05')->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $one = $queries();

    foreach (['2025-06-30', '2025-09-30', '2025-12-31'] as $closeOfBooks) {
        ($this->file)(ReportType::JulyQuarterly, $closeOfBooks, '2026-01-10')->correct(ReportType::JulyQuarterly, $closeOfBooks, '2026-01-11');
    }

    expect($queries())->toBe($one);
});
