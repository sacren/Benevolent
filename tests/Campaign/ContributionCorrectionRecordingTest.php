<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\AuditEntry;
use App\Models\Contribution;
use App\Models\ContributionCorrection;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\FollowUpRequest;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * An owner puts right a contribution's amount or date of receipt (D-138,
 * D-143), every rule then reads the right value (D-141), what was first typed
 * stays readable, and the page says when a recorded report covers it (D-144).
 *
 * The rules' own boundaries are proven in tests/Unit/Donations. Here each
 * fixture is one on which reading the value first typed gives another answer,
 * and each boundary is crossed in both directions. Nothing here is legal
 * advice.
 */

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $this->owner = User::factory()->owner()->create();
    $this->donor = Contributor::factory()->create(['name' => 'Quinn Mistyped', 'employer' => null, 'occupation' => null]);
    $this->gift = fn (int $cents, string $receivedOn, ?Contributor $donor = null): Contribution => Contribution::factory()
        ->for($donor ?? $this->donor)->create(['amount_cents' => $cents, 'received_on' => $receivedOn]);
    $this->correct = fn (Contribution $contribution, string $amount, string $receivedOn) => $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/corrections'), ['amount' => $amount, 'received_on' => $receivedOn]);
    $this->listed = fn (Contribution $contribution): array => collect($this->actingAs($this->owner)
        ->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions'))->firstWhere('id', $contribution->getKey());
});

test('the form names the contribution as it stands', function (): void {
    $gift = ($this->gift)(2550, '2026-06-01');

    $this->actingAs($this->owner)
        ->get($this->campaignUrl('contributions/'.$gift->getKey().'/corrections/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/corrections/Create')
            ->where('contribution', [
                'id' => $gift->getKey(),
                'amount_cents' => 2550,
                'received_on' => '2026-06-01',
                'contributor_name' => 'Quinn Mistyped',
            ]));
});

test('a contribution corrected twice shows the right values, and every earlier one with the day it was replaced', function (): void {
    $gift = ($this->gift)(2500, '2026-06-01');
    $untouched = ($this->gift)(4000, '2026-06-02');

    ($this->correct)($gift, '250.00', '2026-06-01')->assertRedirect(route('contributions.index'));
    $this->travelTo('2026-06-20 12:00:00');
    ($this->correct)($gift, '260', '2026-05-30')->assertRedirect(route('contributions.index'));

    $listed = ($this->listed)($gift);
    [$first, $second] = ContributionCorrection::query()->orderBy('id')->pluck('id')->all();

    expect($listed['amount_cents'])->toBe(26000)
        ->and($listed['received_on'])->toBe('2026-05-30')
        ->and($listed['corrections'])->toBe([
            ['id' => $first, 'amount_cents' => 2500, 'received_on' => '2026-06-01', 'corrected_on' => '2026-06-15'],
            ['id' => $second, 'amount_cents' => 25000, 'received_on' => '2026-06-01', 'corrected_on' => '2026-06-20'],
        ])
        ->and(($this->listed)($untouched)['corrections'])->toBe([])
        ->and(($this->listed)($untouched)['first_typed_follow_up'])->toBeNull()
        ->and(($this->listed)($untouched)['filed_before_correction'])->toBeNull();
});

test('a correction across $200 moves the contributor\'s later contribution, and no other contributor\'s', function (int $from, string $to, bool $before, bool $after, string $laterBefore, string $laterAfter): void {
    $gift = ($this->gift)($from, '2026-05-20');
    $later = ($this->gift)(1000, '2026-05-25');
    $other = Contributor::factory()->create(['employer' => null, 'occupation' => null]);
    $others = ($this->gift)(1000, '2026-05-25', $other);

    $verdicts = fn (): array => [($this->listed)($gift)['itemized'], ($this->listed)($gift)['identification_incomplete'], ($this->listed)($gift)['follow_up']];
    $expected = fn (bool $over): array => [$over, $over, $over ? 'due' : 'not_owed'];
    $total = ($this->listed)($later)['aggregate_cents'];

    expect($verdicts())->toBe($expected($before))
        ->and(($this->listed)($later)['follow_up'])->toBe($laterBefore);

    ($this->correct)($gift, $to, '2026-05-20')->assertSessionHasNoErrors();
    $cents = (int) round((float) $to * 100);

    expect($verdicts())->toBe($expected($after))
        ->and(($this->listed)($later)['follow_up'])->toBe($laterAfter)
        ->and(($this->listed)($later)['aggregate_cents'])->toBe($total - $from + $cents)
        ->and(($this->listed)($later)['calendar_year_aggregate_cents'])->toBe($cents + 1000)
        ->and(($this->listed)($others)['aggregate_cents'])->toBe(1000);
})->with([
    // The later contribution is $10, so it owes a request of its own once the
    // corrected one passes $190.
    'up to exactly $200' => [2500, '200.00', false, false, 'not_owed', 'due'],
    'up to a cent over' => [2500, '200.01', false, true, 'not_owed', 'due'],
    'down to exactly $200' => [25000, '200.00', true, false, 'due', 'due'],
    'down to a cent over' => [25000, '200.01', true, true, 'due', 'due'],
    'down until both make exactly $200' => [25000, '190.00', true, false, 'due', 'not_owed'],
]);

test('the thirty days run from the corrected date of receipt', function (string $from, string $to, string $before, string $after): void {
    $gift = ($this->gift)(25000, $from);

    expect(($this->listed)($gift)['follow_up'])->toBe($before);

    ($this->correct)($gift, '250.00', $to)->assertSessionHasNoErrors();

    expect(($this->listed)($gift)['follow_up'])->toBe($after);
})->with([
    'into them' => ['2026-05-15', '2026-05-16', 'missed', 'due'],
    'out of them' => ['2026-05-16', '2026-05-15', 'due', 'missed'],
]);

test('a date corrected across the end of a House cycle moves the contribution between the two totals', function (string $from, string $to, array $before, array $after): void {
    $this->travelTo('2026-12-01 12:00:00');
    ($this->gift)(15000, '2026-10-01');
    $gift = ($this->gift)(10000, $from);
    $read = fn (): array => array_values(array_intersect_key(($this->listed)($gift), array_flip(['cycle', 'aggregate_cents', 'itemized'])));

    expect($read())->toBe($before);

    ($this->correct)($gift, '100', $to)->assertSessionHasNoErrors();

    expect($read())->toBe($after);
})->with([
    'forward' => ['2026-11-03', '2026-11-04', [2026, 25000, true], [2028, 10000, false]],
    'back' => ['2026-11-04', '2026-11-03', [2028, 10000, false], [2026, 25000, true]],
]);

test('a date corrected across a close of books changes which report was filed before the information arrived', function (string $from, string $to, bool $before): void {
    ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);
    $gift = ($this->gift)(25000, $from);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-04-20']);
    $filed = ['report_type' => 'april_quarterly', 'filed_on' => '2026-04-15', 'arrived_on' => ['2026-04-20'], 'amended_on' => []];

    expect(($this->listed)($gift)['filed_before_answer'])->toBe($before ? $filed : null);

    ($this->correct)($gift, '250', $to)->assertSessionHasNoErrors();

    expect(($this->listed)($gift)['filed_before_answer'])->toBe($before ? null : $filed);
})->with([
    'out of the filed period' => ['2026-03-31', '2026-04-01', true],
    'into it' => ['2026-04-01', '2026-03-31', false],
]);

test('a request made before the corrected receipt stays listed and no longer meets the rule', function (string $receivedOn, bool $meets, string $status): void {
    $gift = ($this->gift)(25000, '2026-05-20');
    FollowUpRequest::factory()->for($gift)->create(['requested_on' => '2026-06-01']);

    expect(($this->listed)($gift)['follow_up'])->toBe('met');

    ($this->correct)($gift, '250', $receivedOn)->assertSessionHasNoErrors();
    $listed = ($this->listed)($gift);

    expect(array_column($listed['follow_up_requests'], 'meets_rule'))->toBe([$meets])
        ->and($listed['follow_up'])->toBe($status)
        ->and($listed['first_typed_follow_up'])->toBe(['follow_up' => 'met', 'read_on' => '2026-06-15']);
})->with([
    'received the day of the request' => ['2026-06-01', true, 'met'],
    'received the day after it' => ['2026-06-02', false, 'due'],
]);

test('what the follow-up read as first typed is read on the day of the first correction, and stays', function (): void {
    // Typed $250 and never asked about: due on the day it was put right, and
    // it must not turn missed later for a request that stopped being owed.
    $gift = ($this->gift)(25000, '2026-06-10');
    ($this->correct)($gift, '25', '2026-06-10')->assertSessionHasNoErrors();
    $asFirstTyped = ['follow_up' => 'due', 'read_on' => '2026-06-15'];

    expect(($this->listed)($gift)['follow_up'])->toBe('not_owed')
        ->and(($this->listed)($gift)['first_typed_follow_up'])->toBe($asFirstTyped);

    // Neither a later day, a later correction, a later request nor a later
    // answer moves it.
    $this->travelTo('2026-08-01 12:00:00');
    ($this->correct)($gift, '300', '2026-06-10')->assertSessionHasNoErrors();
    FollowUpRequest::factory()->for($gift)->create(['requested_on' => '2026-06-16']);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-06-17']);

    expect(($this->listed)($gift)['follow_up'])->toBe('met')
        ->and(($this->listed)($gift)['first_typed_follow_up'])->toBe($asFirstTyped);
});

test('the page names each recorded report that covers a date the contribution ever had and was filed before the day it was corrected', function (string $correctedAt, ?array $expected): void {
    foreach ([
        [ReportType::YearEnd, '2025-12-31', '2026-01-31'],
        [ReportType::AprilQuarterly, '2026-03-31', '2026-04-15'],
        [ReportType::JulyQuarterly, '2026-06-30', '2026-07-15'],
    ] as [$type, $closeOfBooks, $filedOn]) {
        ReportFiling::factory()->create(['report_type' => $type, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn]);
    }
    // Typed in July's period and right in April's; $50, so not itemized, which
    // the line does not ask about. The year-end report covers neither date.
    $gift = ($this->gift)(5000, '2026-04-01');
    $this->travelTo($correctedAt);

    ($this->correct)($gift, '50', '2026-03-31')->assertSessionHasNoErrors();

    expect(($this->listed)($gift)['filed_before_correction'])->toBe($expected);
})->with([
    // Days are UTC days (D-144).
    'the day April\'s was filed' => ['2026-04-15 23:59:59', null],
    'the day after' => ['2026-04-16 00:00:00', ['corrected_on' => '2026-04-16', 'reports' => [
        ['report_type' => 'april_quarterly', 'filed_on' => '2026-04-15', 'amended_on' => []],
    ]]],
    'the day after July\'s was filed' => ['2026-07-16 00:00:00', ['corrected_on' => '2026-07-16', 'reports' => [
        ['report_type' => 'april_quarterly', 'filed_on' => '2026-04-15', 'amended_on' => []],
        ['report_type' => 'july_quarterly', 'filed_on' => '2026-07-15', 'amended_on' => []],
    ]]],
]);

test('a contribution corrected twice is compared with the reports on the day of the last correction', function (): void {
    ReportFiling::factory()->create(['report_type' => ReportType::AprilQuarterly, 'close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);
    $gift = ($this->gift)(5000, '2026-03-30');

    // First corrected on the day the report was filed, which shows nothing.
    $this->travelTo('2026-04-15 12:00:00');
    ($this->correct)($gift, '50', '2026-03-31')->assertSessionHasNoErrors();

    expect(($this->listed)($gift)['filed_before_correction'])->toBeNull();

    $this->travelTo('2026-04-16 12:00:00');
    ($this->correct)($gift, '60', '2026-03-31')->assertSessionHasNoErrors();

    expect(($this->listed)($gift)['filed_before_correction'])->toBe(['corrected_on' => '2026-04-16', 'reports' => [
        ['report_type' => 'april_quarterly', 'filed_on' => '2026-04-15', 'amended_on' => []],
    ]]);
});

test('a correction that changes neither value is refused', function (): void {
    $gift = ($this->gift)(25000, '2026-06-01');

    ($this->correct)($gift, '250.0', '2026-06-01')->assertInvalid(['contribution']);

    expect(ContributionCorrection::query()->count())->toBe(0);

    ($this->correct)($gift, '250.01', '2026-06-01')->assertSessionHasNoErrors();

    expect(ContributionCorrection::query()->count())->toBe(1);
});

test('a corrected value passes the rules a new contribution passes', function (array $change, string $field): void {
    $gift = ($this->gift)(2500, '2026-06-01');
    $right = ['amount' => '250.00', 'received_on' => '2026-06-15'];

    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributions/'.$gift->getKey().'/corrections'), [...$right, ...$change])
        ->assertInvalid([$field]);

    expect($gift->fresh()?->typed())->toBe(['amount_cents' => 2500, 'received_on' => '2026-06-01'])
        ->and(ContributionCorrection::query()->count())->toBe(0);

    ($this->correct)($gift, $right['amount'], $right['received_on'])->assertSessionHasNoErrors();
})->with([
    'no amount' => [['amount' => ''], 'amount'],
    'nothing' => [['amount' => '0.00'], 'amount'],
    'a negative' => [['amount' => '-225'], 'amount'],
    'part of a cent' => [['amount' => '250.001'], 'amount'],
    'no date' => [['received_on' => ''], 'received_on'],
    'tomorrow' => [['received_on' => '2026-06-16'], 'received_on'],
    'before every cycle the product ships' => [['received_on' => '1999-01-01'], 'received_on'],
]);

test('two owners correcting the same contribution leave both earlier values', function (): void {
    // Each holds the row as it was before either acted, as two open forms do.
    $gift = ($this->gift)(2500, '2026-06-01');
    $one = Contribution::query()->findOrFail($gift->getKey());
    $two = Contribution::query()->findOrFail($gift->getKey());

    expect($one->correct(25000, '2026-06-01'))->toBeTrue()
        ->and($two->correct(20000, '2026-06-01'))->toBeTrue()
        ->and($gift->fresh()?->amount_cents)->toBe(20000)
        ->and(ContributionCorrection::query()->orderBy('id')->pluck('amount_cents')->all())->toBe([2500, 25000]);
});

test('the list runs no more queries for more corrected contributions', function (): void {
    $queries = function (): int {
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        $this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk();

        return count(DB::connection('tenant')->getQueryLog());
    };
    ReportFiling::factory()->create();
    ($this->gift)(2500, '2026-03-01')->correct(25000, '2026-03-01');
    $one = $queries();

    foreach (range(1, 4) as $ignored) {
        ($this->gift)(2500, '2026-03-01', Contributor::factory()->create())->correct(25000, '2026-03-02');
    }

    expect($queries())->toBe($one);
});

test('a correction the database fails to store changes nothing and names nobody in the application log (deferral 34)', function (): void {
    $name = 'needle-'.Str::random(12);
    $street = 'street-'.Str::random(12);
    $gift = ($this->gift)(2500, '2026-06-01', Contributor::factory()->create(['name' => $name, 'mailing_address' => $street]));
    DB::statement('alter table contribution_corrections add constraint refuse_every_row check (amount_cents < 0)');

    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    ($this->correct)($gift, '314.15', '2026-06-01')->assertServerError();

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    // The failure itself is logged, with the statement and its values, so the
    // search reads the right file.
    expect($appended)->toContain('refuse_every_row')
        ->and($appended)->not->toContain($name)
        ->and($appended)->not->toContain($street)
        ->and($gift->fresh()?->amount_cents)->toBe(2500);
});

test('correcting writes no audit entry (D-145, deferral 10)', function (): void {
    $gift = ($this->gift)(2500, '2026-06-01');
    $before = AuditEntry::query()->count();

    ($this->correct)($gift, '250', '2026-06-01')->assertSessionHasNoErrors();

    expect($before)->toBeGreaterThan(0)
        ->and(ContributionCorrection::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
