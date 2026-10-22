<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\AuditEntry;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * An owner puts right a report filing's type, close of books or filing date
 * (D-149), what was first typed stays readable (D-153), and the owner is told
 * how many contributors' last day of keeping moved and, from then on, where an
 * earlier value is what keeps a contributor's records (D-152).
 *
 * How long records are then kept is ReportFilingCorrectionRetentionTest's, and
 * what is stored ReportFilingCorrectionStorageTest's. Nothing here is legal
 * advice.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-01 12:00:00');
    $this->owner = User::factory()->owner()->create();
    $this->file = fn (ReportType $type, string $closeOfBooks, string $filedOn): ReportFiling => ReportFiling::factory()
        ->create(['report_type' => $type, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn]);
    $this->donor = function (string ...$receivedOn): Contributor {
        $donor = Contributor::factory()->create();
        foreach ($receivedOn as $day) {
            Contribution::factory()->for($donor)->create(['amount_cents' => 5000, 'received_on' => $day]);
        }

        return $donor;
    };
    $this->correct = fn (ReportFiling $filing, array $change) => $this->actingAs($this->owner)
        ->post($this->campaignUrl('report-filings/'.$filing->getKey().'/corrections'), [...$filing->fresh()->typed(), ...$change]);
    $this->filings = fn (): array => $this->actingAs($this->owner)->get($this->campaignUrl('report-filings'))->assertOk()->inertiaProps('filings');
});

test('the form holds the filing as it stands, and offers the reports the pages name', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    $filing->correct(ReportType::PreElection, '2025-03-30', '2025-04-15');

    $this->actingAs($this->owner)
        ->get($this->campaignUrl('report-filings/'.$filing->getKey().'/corrections/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('report-filings/corrections/Create')
            ->where('filing', [
                'id' => $filing->getKey(),
                'report_type' => 'pre_election',
                'close_of_books' => '2025-03-30',
                'filed_on' => '2025-04-15',
            ])
            ->where('report_types', ['april_quarterly', 'july_quarterly', 'october_quarterly', 'year_end', 'pre_election', 'post_general']));
});

test('each of the three values is put right alone, and no other filing changes', function (array $change): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $other = ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    ($this->correct)($filing, $change)->assertRedirect(route('report-filings.index'))->assertSessionHasNoErrors();

    expect($filing->fresh()?->typed())->toBe(['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15', ...$change])
        ->and($other->fresh()?->typed())->toBe(['report_type' => 'july_quarterly', 'close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15'])
        ->and(ReportFilingCorrection::query()->sole()->report_filing_id)->toBe($filing->getKey());
})->with([
    'the type' => [['report_type' => 'pre_election']],
    'the close of books' => [['close_of_books' => '2025-03-30']],
    'the filing date' => [['filed_on' => '2025-04-14']],
]);

test('a filing corrected twice is listed by its right values, with every earlier one and the day it was replaced', function (): void {
    $april = ($this->file)(ReportType::PreElection, '2025-07-31', '2025-08-05');
    $july = ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    ($this->correct)($april, ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-13'])->assertSessionHasNoErrors();
    $this->travelTo('2026-12-05 12:00:00');
    ($this->correct)($april, ['close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15'])->assertSessionHasNoErrors();
    [$first, $second] = ReportFilingCorrection::query()->orderBy('id')->pluck('id')->all();

    // First typed as closing after July's, so a list still ordered or a
    // period still begun by an earlier value reads otherwise.
    expect(($this->filings)())->toBe([
        [
            'id' => $april->getKey(),
            'report_type' => 'april_quarterly',
            'covers_from' => null,
            'close_of_books' => '2025-03-31',
            'filed_on' => '2025-04-15',
            'amended_on' => [],
            'corrections' => [
                ['id' => $first, 'report_type' => 'pre_election', 'close_of_books' => '2025-07-31', 'filed_on' => '2025-08-05', 'corrected_on' => '2026-12-01'],
                ['id' => $second, 'report_type' => 'april_quarterly', 'close_of_books' => '2025-03-13', 'filed_on' => '2025-08-05', 'corrected_on' => '2026-12-05'],
            ],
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

test('the day a value was replaced is a UTC day', function (string $correctedAt, string $day): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    $this->travelTo($correctedAt);

    ($this->correct)($filing, ['filed_on' => '2025-04-15'])->assertSessionHasNoErrors();

    expect(($this->filings)()[0]['corrections'][0]['corrected_on'])->toBe($day);
})->with([
    'its last minute' => ['2026-12-01 23:59:00', '2026-12-01'],
    'the first minute of the next' => ['2026-12-02 00:00:00', '2026-12-02'],
]);

test('the owner is told how many contributors\' last day of keeping moved', function (string $which, array $change, int $moved): void {
    $filings = [
        'april' => ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05'),
        'july' => ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15'),
        'october' => ($this->file)(ReportType::OctoberQuarterly, '2025-09-30', '2025-10-15'),
    ];
    // Two whom April's report alone covers, one whom October's keeps longer,
    // one whom only October's covers, and one with no last day yet, because
    // no report covers their second contribution.
    ($this->donor)('2025-03-02');
    ($this->donor)('2025-03-02', '2025-03-20');
    ($this->donor)('2025-03-02', '2025-08-02');
    ($this->donor)('2025-08-02');
    ($this->donor)('2025-03-02', '2025-11-02');

    ($this->correct)($filings[$which], $change)
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', "Report filing corrected. Contributors whose last day of keeping moved: $moved.");
})->with([
    'a filing date ten days later moves the two' => ['april', ['filed_on' => '2025-04-15'], 2],
    'a year later, past October\'s, moves the third too' => ['april', ['filed_on' => '2026-04-15'], 3],
    'an earlier one moves nobody, because nothing is shortened' => ['april', ['filed_on' => '2025-04-01'], 0],
    'a type moves nobody' => ['april', ['report_type' => 'pre_election'], 0],
    'a close of books that hands both to July\'s report' => ['april', ['close_of_books' => '2025-03-01'], 2],
    'one that hands only the later contribution over' => ['april', ['close_of_books' => '2025-03-19'], 1],
    'one that leaves two with no last day until a later report' => ['october', ['close_of_books' => '2025-08-01'], 2],
]);

test('a day an earlier value already set is not counted as moved', function (string $first, string $second): void {
    // Kept through 2028-04-20 by one of the two dates it had, so moving the
    // filing date to April 15 changes nothing.
    ($this->donor)('2025-03-02');
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', $first);
    $filing->correct(ReportType::AprilQuarterly, '2025-03-31', $second);

    ($this->correct)($filing, ['filed_on' => '2025-04-15'])
        ->assertInertiaFlash('toast.message', 'Report filing corrected. Contributors whose last day of keeping moved: 0.');
})->with([
    'the date first typed' => ['2025-04-20', '2025-04-10'],
    'the one that stood' => ['2025-04-10', '2025-04-20'],
]);

test('a contributor whom another filing\'s earlier correction moved is not counted again', function (): void {
    // April's correction moves the first alone. July's, made before it, had
    // already moved the second.
    ($this->donor)('2025-03-02');
    ($this->donor)('2025-05-02');
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-05')->correct(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    ($this->correct)($april, ['filed_on' => '2025-04-15'])
        ->assertInertiaFlash('toast.message', 'Report filing corrected. Contributors whose last day of keeping moved: 1.');
});

test('counting runs no more queries for more contributors', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    $queries = function (string $filedOn) use ($filing): int {
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        ($this->correct)($filing, ['filed_on' => $filedOn])->assertRedirect(route('report-filings.index'))->assertSessionHasNoErrors();

        return count(DB::connection('tenant')->getQueryLog());
    };
    ($this->donor)('2025-03-02')->contributions()->sole()->correct(6000, '2025-03-03');
    $one = $queries('2025-04-10');

    foreach (range(1, 4) as $ignored) {
        ($this->donor)('2025-03-02')->contributions()->sole()->correct(6000, '2025-03-03');
    }

    expect($queries('2025-04-15'))->toBe($one);
});

test('the contributions list names the earlier value where it is what keeps the records, and nowhere else', function (): void {
    $gift = ($this->donor)('2025-03-02');
    $other = ($this->donor)('2025-08-02');
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2026-04-15');
    ($this->file)(ReportType::OctoberQuarterly, '2025-09-30', '2025-10-15');
    $line = fn (Contributor $donor): ?array => collect($this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions'))
        ->firstWhere('contributor.id', $donor->getKey())['contributor']['retention']['earlier_filing'];

    expect($line($gift))->toBeNull();

    ($this->correct)($filing, ['filed_on' => '2025-04-15'])->assertSessionHasNoErrors();

    expect($line($gift))->toBe([
        'report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2026-04-15', 'corrected_on' => '2026-12-01', 'covered' => true,
    ])->and($line($other))->toBeNull();
});

test('the same three values again are refused, and nothing is kept', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    ($this->correct)($filing, [])
        ->assertInvalid(['filing' => 'This report filing already has that type, that close of books and that date filed.']);

    expect(ReportFilingCorrection::query()->count())->toBe(0);
});

test('a corrected value passes the rules a new filing passes', function (array $change, string $field, string $message): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');

    ($this->correct)($filing, $change)->assertInvalid([$field => $message]);

    expect($filing->fresh()?->typed())->toBe(['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15'])
        ->and(ReportFilingCorrection::query()->count())->toBe(0);
})->with([
    'a type the pages do not name' => [['report_type' => 'monthly'], 'report_type', 'The selected report type is invalid.'],
    'closed tomorrow' => [['close_of_books' => '2026-12-02'], 'close_of_books', 'The close of books field must be a date before or equal to today.'],
    'filed the day before its close of books' => [['filed_on' => '2025-03-30'], 'filed_on', 'The date filed field must be a date after or equal to close of books.'],
    'filed tomorrow' => [['filed_on' => '2026-12-02'], 'filed_on', 'The date filed field must be a date before or equal to today.'],
    'another filing\'s close of books' => [['close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15'], 'close_of_books', 'A filing with this close of books is already recorded. If this is that report filed again to amend it, record it from the list of filings as an amended report.'],
    'no filing date' => [['filed_on' => null], 'filed_on', 'The date filed field is required.'],
]);

test('a corrected value on the edge of what can have happened is accepted', function (array $change): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    ($this->correct)($filing, $change)->assertSessionHasNoErrors();

    expect($filing->fresh()?->typed())->toMatchArray($change);
})->with([
    'closed and filed today' => [['close_of_books' => '2026-12-01', 'filed_on' => '2026-12-01']],
    'filed on its close of books' => [['filed_on' => '2025-03-31']],
]);

test('a correction the database refuses changes nothing and names nobody in the application log (deferral 34)', function (): void {
    // Another owner records this close of books between the form's check and
    // the write, so the unique index is what refuses it.
    $name = 'needle-'.Str::random(12);
    Contribution::factory()->for(Contributor::factory()->create(['name' => $name]))->create(['received_on' => '2025-03-02']);
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-13', '2025-04-15');
    ReportFilingCorrection::creating(fn () => DB::table('report_filings')->insert(['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15']));

    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    ($this->correct)($filing, ['close_of_books' => '2025-03-31'])->assertServerError();

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    // The refused statement is there, so the search reads what was written.
    expect($appended)->toContain('report_filings_close_of_books_unique')
        ->and($appended)->toContain('2025-03-31')
        ->and($appended)->not->toContain($name)
        ->and($filing->fresh()?->close_of_books->format('Y-m-d'))->toBe('2025-03-13')
        ->and(ReportFilingCorrection::query()->count())->toBe(0);
});

test('correcting writes no audit entry (D-145, deferral 10)', function (): void {
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-05');
    $before = AuditEntry::query()->count();

    ($this->correct)($filing, ['filed_on' => '2025-04-15'])->assertSessionHasNoErrors();

    expect($before)->toBeGreaterThan(0)
        ->and(ReportFilingCorrection::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
