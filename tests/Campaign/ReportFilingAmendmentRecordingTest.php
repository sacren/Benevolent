<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\AuditEntry;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\ReportFiling;
use App\Models\ReportFilingAmendment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * An owner records that a report already recorded was filed again to amend it,
 * and the day (D-156); is told how many contributors' last day of keeping
 * moved (D-162); and reads the day beside each line about a duty that it may
 * or may not have answered (D-160).
 *
 * How long records are then kept is ReportFilingAmendmentRetentionTest's, and
 * what is stored ReportFilingAmendmentStorageTest's. Nothing here is legal
 * advice.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-01 12:00:00');
    $this->owner = User::factory()->owner()->create();
    $this->file = fn (ReportType $type, string $closeOfBooks, string $filedOn): ReportFiling => ReportFiling::factory()
        ->create(['report_type' => $type, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn]);
    $this->donor = function (string ...$receivedOn): Contributor {
        $donor = Contributor::factory()->create(['employer' => null, 'occupation' => null]);
        foreach ($receivedOn as $day) {
            Contribution::factory()->for($donor)->create(['amount_cents' => 25000, 'received_on' => $day]);
        }

        return $donor;
    };
    $this->amend = fn (ReportFiling $filing, ?string $filedOn) => $this->actingAs($this->owner)
        ->post($this->campaignUrl('report-filings/'.$filing->getKey().'/amendments'), ['filed_on' => $filedOn]);
    $this->listed = fn (Contributor $donor): array => collect($this->actingAs($this->owner)
        ->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions'))->firstWhere('contributor.id', $donor->getKey());
});

test('the form names the filing as it stands', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    $filing->correct(ReportType::PreElection, '2025-03-30', '2025-04-15');

    $this->actingAs($this->owner)
        ->get($this->campaignUrl('report-filings/'.$filing->getKey().'/amendments/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('report-filings/amendments/Create')
            ->where('filing', [
                'id' => $filing->getKey(),
                'report_type' => 'pre_election',
                'close_of_books' => '2025-03-30',
                'filed_on' => '2025-04-15',
            ]));
});

test('three amended reports are listed in date order beside a filing that does not change, and beside no other', function (): void {
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $july = ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    // The latest in the middle, so neither the last recorded nor the first
    // stands in for it.
    foreach (['2025-05-20', '2026-10-10', '2026-01-15'] as $day) {
        ($this->amend)($april, $day)->assertRedirect(route('report-filings.index'))->assertSessionHasNoErrors();
    }

    expect($this->actingAs($this->owner)->get($this->campaignUrl('report-filings'))->assertOk()->inertiaProps('filings'))->toBe([
        [
            'id' => $april->getKey(),
            'report_type' => 'april_quarterly',
            'covers_from' => null,
            'close_of_books' => '2025-03-31',
            'filed_on' => '2025-04-15',
            'amended_on' => ['2025-05-20', '2026-01-15', '2026-10-10'],
            'corrections' => [],
        ],
        [
            'id' => $july->getKey(),
            'report_type' => 'july_quarterly',
            'covers_from' => '2025-04-01',
            'close_of_books' => '2025-06-30',
            'filed_on' => '2025-07-15',
            'amended_on' => [],
            'corrections' => [],
        ],
    ]);
});

test('a day that cannot have happened is refused, and nothing is recorded', function (?string $day, string $message): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    ($this->amend)($filing, $day)->assertInvalid(['filed_on' => $message]);

    expect(ReportFilingAmendment::query()->count())->toBe(0);
})->with([
    'tomorrow' => ['2026-12-02', 'The date filed again field must be a date before or equal to today.'],
    'the day before the filing' => ['2025-04-14', 'The date filed again field must be a date after or equal to 2025-04-15.'],
    'no day' => [null, 'The date filed again field is required.'],
    'not a day' => ['May 20th', 'The date filed again field must match the format Y-m-d.'],
]);

test('a day on the edge of what can have happened is recorded', function (string $day): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    ($this->amend)($filing, $day)->assertRedirect(route('report-filings.index'))->assertSessionHasNoErrors();

    expect($filing->fresh()->lastAmendedOn())->toBe($day);
})->with([
    'today' => ['2026-12-01'],
    'the day of the filing' => ['2025-04-15'],
]);

test('the day is compared with the filing date that stands, not the one first typed', function (string $typed, string $right, bool $accepted): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', $typed);
    $filing->correct(ReportType::AprilQuarterly, '2025-03-31', $right);

    $response = ($this->amend)($filing, '2025-04-10');

    $accepted ? $response->assertSessionHasNoErrors() : $response->assertInvalid(['filed_on' => "The date filed again field must be a date after or equal to $right."]);
    expect(ReportFilingAmendment::query()->count())->toBe($accepted ? 1 : 0);
})->with([
    'corrected to a later day' => ['2025-04-05', '2025-04-15', false],
    'corrected to an earlier one' => ['2025-04-15', '2025-04-05', true],
]);

test('the same day twice for one filing is refused, and another filing may have that day', function (): void {
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $july = ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');
    ($this->amend)($april, '2025-08-20')->assertSessionHasNoErrors();

    ($this->amend)($april, '2025-08-20')
        ->assertInvalid(['filed_on' => 'An amended report filed on that day is already recorded for this filing.']);

    expect(ReportFilingAmendment::query()->count())->toBe(1);

    ($this->amend)($july, '2025-08-20')->assertSessionHasNoErrors();

    expect(ReportFilingAmendment::query()->count())->toBe(2);
});

test('the owner is told how many contributors\' last day of keeping this amended report moved', function (array $already, string $day, int $moved): void {
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');
    // October's was amended too, so a count that undoes the last amended
    // report of every filing finds two more.
    ($this->file)(ReportType::OctoberQuarterly, '2025-09-30', '2025-10-15')->amend('2026-02-01');
    // Two whom April's report alone covers, one whom October's keeps longer,
    // one whom only October's covers, and one with no last day, because no
    // report covers their second contribution.
    ($this->donor)('2025-03-02');
    ($this->donor)('2025-03-02', '2025-03-20');
    ($this->donor)('2025-03-02', '2025-08-02');
    ($this->donor)('2025-08-02');
    ($this->donor)('2025-03-02', '2025-11-02');
    foreach ($already as $earlier) {
        $april->amend($earlier);
    }

    ($this->amend)($april, $day)
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', "Amended report recorded. Contributors whose last day of keeping moved: $moved.");
})->with([
    'the first, which moves the two' => [[], '2025-05-20', 2],
    'one past October\'s, which moves the third too' => [[], '2026-02-02', 3],
    'one on the filing\'s own day, which moves nobody' => [[], '2025-04-15', 0],
    'one later than another already recorded' => [['2025-05-20'], '2025-06-01', 2],
    'one earlier than another already recorded, which moves nobody' => [['2025-05-20'], '2025-05-10', 0],
]);

test('the number leaves out whoever an earlier correction of the same filing moved', function (): void {
    // Corrected to five days later, which moved this donor; filed again on
    // that day, which moves nobody.
    ($this->donor)('2025-03-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-10');
    $april->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    ($this->amend)($april, '2025-04-15')
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', 'Amended report recorded. Contributors whose last day of keeping moved: 0.');
});

test('counting runs no more queries for more contributors', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $queries = function (string $day) use ($filing): int {
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        ($this->amend)($filing, $day)->assertRedirect(route('report-filings.index'))->assertSessionHasNoErrors();

        return count(DB::connection('tenant')->getQueryLog());
    };
    ($this->donor)('2025-03-02')->contributions()->sole()->correct(6000, '2025-03-03');
    $one = $queries('2025-05-10');

    foreach (range(1, 4) as $ignored) {
        ($this->donor)('2025-03-02')->contributions()->sole()->correct(6000, '2025-03-03');
    }

    expect($queries('2025-05-20'))->toBe($one);
});

test('the contributions list names the amended report that sets the last day, and nowhere else', function (): void {
    $moved = ($this->donor)('2025-03-02');
    $other = ($this->donor)('2025-08-02');
    // The day shown for one whom no report yet covers whole is April's too.
    $uncovered = ($this->donor)('2025-03-02', '2025-11-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    ($this->file)(ReportType::OctoberQuarterly, '2025-09-30', '2025-10-15');
    $named = fn (Contributor $donor): array => array_intersect_key(($this->listed)($donor)['contributor']['retention'], ['kept_through' => 0, 'amended_on' => 0]);

    expect($named($moved))->toBe(['kept_through' => '2028-04-15', 'amended_on' => null]);

    ($this->amend)($april, '2025-05-20')->assertSessionHasNoErrors();

    expect($named($moved))->toBe(['kept_through' => '2028-05-20', 'amended_on' => '2025-05-20'])
        ->and($named($uncovered))->toBe(['kept_through' => '2028-05-20', 'amended_on' => '2025-05-20'])
        ->and($named($other))->toBe(['kept_through' => '2028-10-15', 'amended_on' => null]);
});

test('the line about late information stays, and adds each amended report filed on the day it first arrived or later', function (string $day, array $listed): void {
    $donor = ($this->donor)('2026-03-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2026-03-31', '2026-04-15');
    ($this->file)(ReportType::JulyQuarterly, '2026-06-30', '2026-07-15')->amend('2026-08-01');
    ContributorAnswer::factory()->for($donor)->create(['received_on' => '2026-04-20', 'occupation' => 'Nurse', 'employer' => null]);
    ContributorAnswer::factory()->for($donor)->create(['received_on' => '2026-05-10', 'occupation' => null, 'employer' => 'Riverside Hospital']);

    ($this->amend)($april, $day)->assertSessionHasNoErrors();

    expect(($this->listed)($donor)['filed_before_answer'])->toBe([
        'report_type' => 'april_quarterly',
        'filed_on' => '2026-04-15',
        'arrived_on' => ['2026-04-20', '2026-05-10'],
        'amended_on' => $listed,
    ]);
})->with([
    'the day before the first arrival' => ['2026-04-19', []],
    'the day of it' => ['2026-04-20', ['2026-04-20']],
    'the day after it' => ['2026-04-21', ['2026-04-21']],
    'after the last arrival' => ['2026-05-11', ['2026-05-11']],
]);

test('the two lines about a correction stay, and add each amended report filed on the day of the last one or later', function (string $day, array $listed): void {
    $donor = ($this->donor)('2026-03-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2026-03-31', '2026-04-15');
    ($this->file)(ReportType::JulyQuarterly, '2026-06-30', '2026-07-15')->amend('2026-08-01');
    $this->travelTo('2026-04-20 12:00:00');
    $donor->contributions()->sole()->correct(30000, '2026-03-02');
    $this->travelTo('2026-05-10 12:00:00');
    $donor->contributions()->sole()->correct(35000, '2026-03-02');
    $this->travelTo('2026-12-01 12:00:00');

    ($this->amend)($april, $day)->assertSessionHasNoErrors();

    $row = ($this->listed)($donor);
    expect($row['filed_before_correction'])->toBe([
        'corrected_on' => '2026-05-10',
        'reports' => [['report_type' => 'april_quarterly', 'filed_on' => '2026-04-15', 'amended_on' => $listed]],
    ])->and($row['contributor']['retention'])->toMatchArray(['amendment_unread' => true, 'amended_since' => $listed]);
})->with([
    'between the two corrections' => ['2026-04-21', []],
    'the day before the last' => ['2026-05-09', []],
    'the day of it' => ['2026-05-10', ['2026-05-10']],
    'the day after it' => ['2026-05-11', ['2026-05-11']],
]);

test('each report a corrected contribution names carries its own amended days', function (): void {
    // Typed in July's period and right in April's, and corrected after both.
    $donor = ($this->donor)('2026-04-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2026-03-31', '2026-04-15');
    $july = ($this->file)(ReportType::JulyQuarterly, '2026-06-30', '2026-07-15');
    $this->travelTo('2026-08-01 12:00:00');
    $donor->contributions()->sole()->correct(25000, '2026-03-02');
    $this->travelTo('2026-12-01 12:00:00');

    foreach ([[$july, '2026-09-10'], [$april, '2026-10-05'], [$april, '2026-09-10'], [$july, '2026-09-01']] as [$filing, $day]) {
        ($this->amend)($filing, $day)->assertSessionHasNoErrors();
    }

    $row = ($this->listed)($donor);
    expect($row['filed_before_correction']['reports'])->toBe([
        ['report_type' => 'april_quarterly', 'filed_on' => '2026-04-15', 'amended_on' => ['2026-09-10', '2026-10-05']],
        ['report_type' => 'july_quarterly', 'filed_on' => '2026-07-15', 'amended_on' => ['2026-09-01', '2026-09-10']],
    ])
        // Under the donor, each day once and in order, July's earliest first.
        ->and($row['contributor']['retention']['amended_since'])->toBe(['2026-09-01', '2026-09-10', '2026-10-05']);
});

test('an amended report says nothing under a donor with no correction', function (): void {
    $donor = ($this->donor)('2026-03-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2026-03-31', '2026-04-15');

    ($this->amend)($april, '2026-05-20')->assertSessionHasNoErrors();

    $row = ($this->listed)($donor);
    expect($row['filed_before_answer'])->toBeNull()
        ->and($row['filed_before_correction'])->toBeNull()
        ->and($row['contributor']['retention'])->toMatchArray(['amendment_unread' => false, 'amended_since' => []]);
});

test('an amended report the database refuses names nobody in the application log (deferral 34)', function (): void {
    // Another owner records this day between the writer's check and its insert,
    // so the unique index is what refuses it.
    $name = 'needle-'.Str::random(12);
    Contribution::factory()->for(Contributor::factory()->create(['name' => $name]))->create(['received_on' => '2025-03-02']);
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    ReportFilingAmendment::creating(fn () => DB::table('report_filing_amendments')->insert(['report_filing_id' => $filing->getKey(), 'filed_on' => '2025-05-20']));

    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    ($this->amend)($filing, '2025-05-20')->assertServerError();

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    // The refused statement is there, so the search reads what was written.
    expect($appended)->toContain('insert into "report_filing_amendments"')
        ->and($appended)->not->toContain($name)
        ->and(ReportFilingAmendment::query()->count())->toBe(0);
});

test('recording an amended report writes no audit entry (D-145, deferral 10)', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $before = AuditEntry::query()->count();

    ($this->amend)($filing, '2025-05-20')->assertSessionHasNoErrors();

    expect($before)->toBeGreaterThan(0)
        ->and(ReportFilingAmendment::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
