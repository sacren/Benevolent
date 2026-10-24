<?php

declare(strict_types=1);

use App\Donations\RecordedFilings;
use App\Donations\ReportType;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ReportFiling;
use App\Models\ReportFilingAmendment;
use App\Models\ReportFilingCorrection;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * How long donors' records are kept once a report that covers them was filed
 * again to amend it: three years from the latest of the days it was filed
 * (D-156), in every list of filings that ever stood (D-159).
 *
 * No FEC rule was found that says whether an amended report starts the three
 * years again. The longer reading is taken, because erasing too soon cannot be
 * repaired. Nothing here is legal advice.
 */

beforeEach(function (): void {
    $this->travelTo('2028-03-15 12:00:00');
    $this->owner = User::factory()->owner()->create();
    $this->donor = Contributor::factory()->create();
    $this->gift = fn (string $receivedOn, ?Contributor $donor = null): Contribution => Contribution::factory()
        ->for($donor ?? $this->donor)->create(['received_on' => $receivedOn]);
    $this->file = fn (ReportType $type, string $closeOfBooks, string $filedOn): ReportFiling => ReportFiling::factory()
        ->create(['report_type' => $type, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn]);
    $this->retention = fn (?Contributor $donor = null): array => ($donor ?? $this->donor)->fresh()->retention(
        new RecordedFilings(array_values(ReportFiling::query()->with(['corrections', 'amendments'])->get()->all())),
        now()->format('Y-m-d'),
    );
    $this->erase = fn () => $this->actingAs($this->owner)->delete($this->campaignUrl('contributors/'.$this->donor->getKey()));
});

/**
 * What happened to a filing, in order: a string is a day it was filed again, a
 * pair the close of books and the filing date it was corrected to.
 *
 * @param  list<string|array{string, string}>  $acts
 */
function actOnFiling(ReportFiling $filing, array $acts): void
{
    foreach ($acts as $act) {
        is_string($act) ? $filing->amend($act) : $filing->correct($filing->report_type, ...$act);
    }
}

test('records are kept through three years from the latest day, and erasable the day after', function (string $receivedOn, array $typed, array $acts, string $keptThrough, string $dayAfter, ?string $amendedOn, string $because): void {
    ($this->gift)($receivedOn);
    // A donor another report covers, whom nothing here moves.
    $other = Contributor::factory()->create();
    ($this->gift)('2025-08-02', $other);
    $filing = ($this->file)(ReportType::AprilQuarterly, ...$typed);
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15');
    ($this->file)(ReportType::OctoberQuarterly, '2025-09-30', '2025-10-15');
    $others = ($this->retention)($other);

    actOnFiling($filing, $acts);

    expect(($this->retention)())->toMatchArray(['kept_through' => $keptThrough, 'amended_on' => $amendedOn])
        ->and(($this->retention)($other))->toBe($others)
        ->and($others['kept_through'])->toBe('2028-10-15');

    // The page and the erasure read the same answer.
    $listed = $this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions');
    expect(collect($listed)->firstWhere('contributor.id', $this->donor->getKey())['contributor']['retention']['kept_through'])->toBe($keptThrough);

    $this->travelTo($keptThrough.' 23:59:00');
    ($this->erase)()->assertSessionHasErrors(['contributor' => "These records are kept through $keptThrough$because"]);
    $this->assertModelExists($this->donor);

    $this->travelTo($dayAfter.' 00:01:00');
    ($this->erase)()->assertSessionHasNoErrors();
    $this->assertModelMissing($this->donor);
})->with([
    'amended once' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2025-05-20'],
        '2028-05-20', '2028-05-21', '2025-05-20',
        '. The report closing 2025-03-31 and filed 2025-04-15 was filed again on 2025-05-20 to amend it.',
    ],
    'amended three times, the second the latest' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2025-05-20', '2027-04-10', '2026-01-15'],
        '2030-04-10', '2030-04-11', '2027-04-10',
        '. The report closing 2025-03-31 and filed 2025-04-15 was filed again on 2027-04-10 to amend it.',
    ],
    'amended on the day it was filed, which moves nothing' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2025-04-15'],
        '2028-04-15', '2028-04-16', null, '.',
    ],
    'amended the day after it was filed, which is named' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2025-04-16'],
        '2028-04-16', '2028-04-17', '2025-04-16',
        '. The report closing 2025-03-31 and filed 2025-04-15 was filed again on 2025-04-16 to amend it.',
    ],
    // 2031 is no leap year: the later reading, as for a filing date.
    'amended on the 29th of February' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2028-02-29'],
        '2031-03-01', '2031-03-02', '2028-02-29',
        '. The report closing 2025-03-31 and filed 2025-04-15 was filed again on 2028-02-29 to amend it.',
    ],
    'amended, and then its filing date corrected past that day' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2025-05-20', ['2025-03-31', '2025-06-01']],
        '2028-06-01', '2028-06-02', null, '.',
    ],
    'amended, and then its filing date corrected to another earlier day' => [
        '2025-03-02', ['2025-03-31', '2025-04-15'], ['2025-05-20', ['2025-03-31', '2025-04-10']],
        '2028-05-20', '2028-05-21', '2025-05-20',
        '. The report closing 2025-03-31 and filed 2025-04-10 was filed again on 2025-05-20 to amend it.',
    ],
    // April's close of books typed late: only the list as it stood holds this
    // gift in April's period, and July's would let it go on 2028-07-16.
    'amended, and then its close of books corrected' => [
        '2025-04-05', ['2025-04-13', '2025-04-15'], ['2025-08-20', ['2025-03-31', '2025-04-15']],
        '2028-08-20', '2028-08-21', '2025-08-20',
        ', because a report filing was recorded as closing 2025-04-13 and filed 2025-04-15 until it was corrected 2028-03-15. The report closing 2025-04-13 and filed 2025-04-15 was filed again on 2025-08-20 to amend it.',
    ],
    'its close of books corrected, and then amended' => [
        '2025-04-05', ['2025-04-13', '2025-04-15'], [['2025-03-31', '2025-04-15'], '2025-08-20'],
        '2028-08-20', '2028-08-21', '2025-08-20',
        ', because a report filing was recorded as closing 2025-04-13 and filed 2025-04-15 until it was corrected 2028-03-15. The report closing 2025-04-13 and filed 2025-04-15 was filed again on 2025-08-20 to amend it.',
    ],
    'amended between two corrections' => [
        '2025-04-05', ['2025-04-13', '2025-04-15'], [['2025-04-12', '2025-04-15'], '2025-08-20', ['2025-03-31', '2025-04-15']],
        '2028-08-20', '2028-08-21', '2025-08-20',
        ', because a report filing was recorded as closing 2025-04-12 and filed 2025-04-15 until it was corrected 2028-03-15. The report closing 2025-04-12 and filed 2025-04-15 was filed again on 2025-08-20 to amend it.',
    ],
]);

test('the filing named is the one amended, not the one whose correction made the difference', function (): void {
    // April typed as closing early left this gift to July, and July is the one
    // filed again.
    ($this->gift)('2025-03-20');
    $april = ($this->file)(ReportType::AprilQuarterly, '2025-03-13', '2025-04-15');
    ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-15')->amend('2025-09-01');
    $april->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');

    expect(($this->retention)())->toMatchArray([
        'kept_through' => '2028-09-01',
        'kept_by' => ['report_type' => 'july_quarterly', 'close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15'],
        'amended_on' => '2025-09-01',
        'earlier_filing' => ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-13', 'filed_on' => '2025-04-15', 'corrected_on' => '2028-03-15', 'covered' => true],
    ]);
    ($this->erase)()->assertSessionHasErrors(['contributor' => 'These records are kept through 2028-09-01, because a report filing was recorded as closing 2025-03-13 and filed 2025-04-15 until it was corrected 2028-03-15. The report closing 2025-06-30 and filed 2025-07-15 was filed again on 2025-09-01 to amend it.']);
});

test('of two filings that once shared a close of books, the one with the later latest day covers', function (string $amended, bool $earlier): void {
    // July's close of books typed on April's row, put right, then July
    // recorded: asked of the list as it stood, the two share it (D-151).
    // July's is filed first of the two days that follow, April's second, so
    // the first filing dates alone decide for July.
    ($this->gift)('2025-06-20');
    $filings = ['april' => ($this->file)(ReportType::AprilQuarterly, '2025-06-30', '2025-07-20')];
    $filings['april']->correct(ReportType::AprilQuarterly, '2025-03-31', '2025-07-20');
    $filings['july'] = ($this->file)(ReportType::JulyQuarterly, '2025-06-30', '2025-07-25');

    $filings[$amended]->amend('2027-04-10');

    expect(($this->retention)()['kept_through'])->toBe('2030-04-10')
        ->and(($this->retention)()['earlier_filing'] !== null)->toBe($earlier);
})->with([
    'the one filed first is amended' => ['april', true],
    'the one filed second is' => ['july', false],
]);

test('a contribution no report covers keeps the records, and no amended report is named for it', function (): void {
    ($this->gift)('2025-03-02');
    ($this->gift)('2025-08-02');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15')->amend('2025-05-20');
    $this->travelTo('2035-01-01 12:00:00');

    expect(($this->retention)())->toMatchArray(['erasable' => false, 'uncovered' => true]);
    ($this->erase)()->assertSessionHasErrors(['contributor' => 'A contribution from this contributor is not yet covered by a recorded report.']);
    $this->assertModelExists($this->donor);
});

test('erasing one contributor leaves the amended report that keeps another', function (): void {
    // The year-end report, never amended, covers the one erased; April's
    // first filing alone would have let the other go too.
    ($this->gift)('2024-11-02');
    $kept = Contributor::factory()->create();
    ($this->gift)('2025-03-02', $kept);
    ($this->file)(ReportType::YearEnd, '2024-12-31', '2025-01-31');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15')->amend('2025-05-20');
    $this->travelTo('2028-05-20 12:00:00');

    ($this->erase)()->assertSessionHasNoErrors();

    $this->assertModelMissing($this->donor);
    expect(($this->retention)($kept))->toMatchArray(['kept_through' => '2028-05-20', 'amended_on' => '2025-05-20', 'erasable' => false]);
});

test('over generated histories the answer is the longest, worked out apart from the rule, and never sooner for an amended report', function (): void {
    $random = new Randomizer(new Mt19937(19));
    $day = fn (int $days): string => (new DateTimeImmutable('2025-01-01'))->modify("+$days days")->format('Y-m-d');
    $typed = function () use ($random, $day): array {
        $close = $random->getInt(1, 5) * 30;

        return ['close_of_books' => $day($close), 'filed_on' => $day($close + $random->getInt(0, 40))];
    };
    $wrong = $sooner = $shared = $moved = 0;

    for ($history = 0; $history < 1500; $history++) {
        $now = array_map($typed, range(1, $random->getInt(1, 3)));
        $stood = [$now];
        $days = array_fill(0, count($now), []);
        $filings = array_map(fn (): ReportFiling => new ReportFiling(['report_type' => 'april_quarterly']), $now);
        $corrections = array_fill(0, count($now), []);

        // Three acts, each on a filing picked at random.
        for ($act = 1; $act <= 3; $act++) {
            $at = $random->getInt(0, count($now) - 1);
            if ($random->getInt(0, 1) === 1) {
                $days[$at][] = $day($random->getInt(30, 900));

                continue;
            }
            $corrections[$at][] = (new ReportFilingCorrection(['report_type' => 'april_quarterly', ...$now[$at]]))->forceFill(['id' => $act, 'created_at' => '2028-03-15']);
            $now[$at] = $typed();
            $stood[] = $now;
        }

        foreach ($filings as $index => $filing) {
            $filing->fill($now[$index])
                ->setRelation('corrections', new Collection($corrections[$index]))
                ->setRelation('amendments', new Collection(array_map(fn (string $filedOn): ReportFilingAmendment => new ReportFilingAmendment(['filed_on' => $filedOn]), $days[$index])));
        }

        $gifts = [$day($random->getInt(0, 150)), $day($random->getInt(0, 150))];
        $donor = (new Contributor)->setRelation('contributions', new Collection(array_map(
            fn (string $receivedOn): Contribution => (new Contribution(['amount_cents' => 5000, 'received_on' => $receivedOn]))->setRelation('corrections', new Collection),
            $gifts,
        )));

        // The longest: in each list that stood, each gift's nearest close of
        // books, and the latest day of any filing that held it.
        $longest = function (array $days) use ($stood, $gifts): ?string {
            $until = [];
            foreach ($stood as $list) {
                foreach ($gifts as $gift) {
                    $closes = array_filter(array_column($list, 'close_of_books'), fn (string $close): bool => $close >= $gift);
                    if ($closes === []) {
                        return null;
                    }
                    foreach ($list as $index => $filing) {
                        if ($filing['close_of_books'] === min($closes)) {
                            $until[] = date('Y-m-d', (int) strtotime(max([$filing['filed_on'], ...$days[$index]]).' +3 years'));
                        }
                    }
                }
            }

            return max($until);
        };

        $kept = $donor->lastDayKept(new RecordedFilings($filings), '2028-03-15');
        $unamended = $longest(array_fill(0, count($now), []));
        $wrong += (int) ($kept !== $longest($days));
        $sooner += (int) ($kept < $unamended);
        $moved += (int) ($kept !== $unamended);
        $shared += (int) collect($stood)->contains(fn (array $list): bool => count(array_unique(array_column($list, 'close_of_books'))) < count($list));
    }

    expect(['wrong' => $wrong, 'sooner' => $sooner])->toBe(['wrong' => 0, 'sooner' => 0])
        // So that it asked something: amended reports that moved the day, and
        // lists with a shared close of books.
        ->and($moved)->toBeGreaterThan(100)
        ->and($shared)->toBeGreaterThan(100);
});

test('the number a correction reports leaves out whoever an amended report already keeps as long', function (string $filedOn, int $moved): void {
    ($this->gift)('2025-03-02');
    $filing = ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15');
    $filing->amend('2025-05-20');

    $this->actingAs($this->owner)
        ->post($this->campaignUrl("report-filings/{$filing->getKey()}/corrections"), ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => $filedOn])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', "Report filing corrected. Contributors whose last day of keeping moved: $moved.");
})->with([
    'to the amended day, which moves nobody' => ['2025-05-20', 0],
    'to the day after it' => ['2025-05-21', 1],
]);

test('the contributions list runs no more queries for more amended reports', function (): void {
    $queries = function (): int {
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        $this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk();

        return count(DB::connection('tenant')->getQueryLog());
    };
    ($this->gift)('2025-03-02');
    ($this->file)(ReportType::AprilQuarterly, '2025-03-31', '2025-04-15')->amend('2025-05-20');
    $one = $queries();

    foreach (['2025-06-30', '2025-09-30', '2025-12-31'] as $closeOfBooks) {
        actOnFiling(($this->file)(ReportType::JulyQuarterly, $closeOfBooks, '2026-01-10'), ['2026-02-01', '2026-03-01']);
    }

    expect($queries())->toBe($one);
});
