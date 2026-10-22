<?php

declare(strict_types=1);

use App\Models\AuditEntry;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * An owner records a contribution and lists what the campaign received, each
 * with its contributor and the itemization App\Donations\Itemization::of
 * computes (D-101). The rule's own boundaries are proven in
 * tests/Unit/Donations/ItemizationTest.php; here the fixtures sit on both
 * sides of each boundary again only so that the page is shown to pass the
 * rule the right rows: two sources, two cycles, and $200 exactly beside an
 * aggregate over it. Nothing here is legal advice.
 */

/**
 * A contribution as the form posts it, from a new contributor.
 *
 * @param  array<string, string|int|null>  $overrides
 * @return array<string, string|int|null>
 */
function contributionForm(array $overrides = []): array
{
    return [
        'name' => 'Morgan Giver',
        'mailing_address' => '48 Maple Avenue, Dayton, OH 45402',
        'employer' => 'Riverside Hospital',
        'occupation' => 'Nurse',
        'amount' => '250.00',
        'received_on' => '2025-05-01',
        ...$overrides,
    ];
}

test('an owner records a contribution from a new contributor', function (): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm())
        ->assertRedirect(route('contributions.index'));

    $contributor = Contributor::query()->sole();
    $contribution = Contribution::query()->sole();

    expect($contributor->only(['name', 'mailing_address', 'employer', 'occupation']))->toBe([
        'name' => 'Morgan Giver',
        'mailing_address' => '48 Maple Avenue, Dayton, OH 45402',
        'employer' => 'Riverside Hospital',
        'occupation' => 'Nurse',
    ])
        ->and($contribution->contributor_id)->toBe($contributor->getKey())
        ->and($contribution->amount_cents)->toBe(25000)
        ->and($contribution->received_on->format('Y-m-d'))->toBe('2025-05-01');
});

test('a contribution from a contributor already recorded is aggregated under that row, and no second row is made', function (): void {
    $owner = User::factory()->owner()->create();
    $existing = Contributor::factory()->create(['name' => 'Morgan Giver']);
    $other = Contributor::factory()->create(['name' => 'Riley Other']);

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), [
        'contributor_id' => $existing->getKey(),
        'amount' => '20.5',
        'received_on' => '2025-05-01',
    ])->assertRedirect(route('contributions.index'));

    expect(Contributor::query()->count())->toBe(2)
        ->and(Contribution::query()->sole()->only(['contributor_id', 'amount_cents']))
        ->toBe(['contributor_id' => $existing->getKey(), 'amount_cents' => 2050])
        ->and($other->contributions()->count())->toBe(0);
});

test('employer and occupation may be left blank, and are stored as missing', function (): void {
    // Best efforts makes a missing answer lawful (D-101), so the form does not
    // insist on what the contributor may not have given.
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm(['employer' => '', 'occupation' => '']))
        ->assertRedirect(route('contributions.index'));

    expect(Contributor::query()->sole()->only(['employer', 'occupation']))->toBe(['employer' => null, 'occupation' => null]);
});

test('the list shows each contribution with its contributor and its itemization', function (): void {
    $owner = User::factory()->owner()->create();
    $avery = Contributor::factory()->create([
        'name' => 'Avery Source',
        'mailing_address' => '9 Oak Lane, Boise, ID 83702',
        'employer' => null,
        'occupation' => 'Retired',
    ]);
    $blake = Contributor::factory()->create(['name' => 'Blake Source']);

    // Avery: $150 then $75 in the 2026 cycle, so the second carries the
    // aggregate over $200 and the first does not; then $100 in the 2028 cycle,
    // which starts again. Blake: $200.00 exactly, received between Avery's
    // two, so a rule that ignored the source would put Avery's $75 at $425.
    $first = Contribution::factory()->for($avery)->create(['amount_cents' => 15000, 'received_on' => '2025-03-01']);
    $exact = Contribution::factory()->for($blake)->create(['amount_cents' => 20000, 'received_on' => '2025-04-01']);
    $over = Contribution::factory()->for($avery)->create(['amount_cents' => 7500, 'received_on' => '2025-06-01']);
    $nextCycle = Contribution::factory()->for($avery)->create(['amount_cents' => 10000, 'received_on' => '2026-11-04']);

    $this->actingAs($owner)->get($this->campaignUrl('contributions'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/Index')
            ->has('contributions', 4)
            // Newest receipt first.
            ->where('contributions.0.id', $nextCycle->getKey())
            ->where('contributions.0.cycle', 2028)
            ->where('contributions.0.aggregate_cents', 10000)
            ->where('contributions.0.itemized', false)
            ->where('contributions.1.id', $over->getKey())
            ->where('contributions.1.cycle', 2026)
            ->where('contributions.1.aggregate_cents', 22500)
            ->where('contributions.1.itemized', true)
            ->where('contributions.2.id', $exact->getKey())
            ->where('contributions.2.aggregate_cents', 20000)
            ->where('contributions.2.itemized', false)
            ->where('contributions.3.id', $first->getKey())
            ->where('contributions.3.amount_cents', 15000)
            ->where('contributions.3.received_on', '2025-03-01')
            ->where('contributions.3.aggregate_cents', 15000)
            ->where('contributions.3.itemized', false)
            ->where('contributions.3.contributor', [
                'id' => $avery->getKey(),
                'name' => 'Avery Source',
                'mailing_address' => '9 Oak Lane, Boise, ID 83702',
                'employer' => null,
                'occupation' => 'Retired',
                'answerable' => true,
                'answers' => [],
                // No filing recorded, so nothing covers the contribution and
                // the contributor is kept (ContributorErasureTest owns the
                // rule's cases).
                'retention' => ['kept_through' => null, 'kept_by' => null, 'amended_on' => null, 'erasable' => false, 'earlier_date' => null, 'earlier_filing' => null, 'amendment_unread' => false, 'amended_since' => []],
            ])
            ->where('contributions.2.contributor.name', 'Blake Source')
        );
});

test('the list shows each contribution\'s calendar-year total, whether it must be identified, and whether its contributor lacks what that needs', function (): void {
    $owner = User::factory()->owner()->create();
    $casey = Contributor::factory()->create(['employer' => null, 'occupation' => 'Teacher']);
    $dana = Contributor::factory()->create(['employer' => 'Riverside Hospital', 'occupation' => 'Nurse']);

    // The rule's boundaries are proven in
    // tests/Unit/Donations/CalendarYearRecordkeepingTest.php. Here the two
    // totals are kept apart, so a page given the cycle's total fails. Casey:
    // $150 on the 2026 general and $60 the day after, two cycles but one
    // calendar year, so the second is over $200 and Casey has no employer.
    // Dana: $250 on December 31 and $50 on January 1, one cycle but two
    // calendar years, so the second starts again.
    $caseyFirst = Contribution::factory()->for($casey)->create(['amount_cents' => 15000, 'received_on' => '2026-11-03']);
    $caseySecond = Contribution::factory()->for($casey)->create(['amount_cents' => 6000, 'received_on' => '2026-11-04']);
    $danaFirst = Contribution::factory()->for($dana)->create(['amount_cents' => 25000, 'received_on' => '2025-12-31']);
    $danaSecond = Contribution::factory()->for($dana)->create(['amount_cents' => 5000, 'received_on' => '2026-01-01']);

    $this->actingAs($owner)->get($this->campaignUrl('contributions'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/Index')
            ->has('contributions', 4)
            ->where('contributions.0.id', $caseySecond->getKey())
            ->where('contributions.0.calendar_year_aggregate_cents', 21000)
            ->where('contributions.0.identification_required', true)
            ->where('contributions.0.identification_incomplete', true)
            ->where('contributions.1.id', $caseyFirst->getKey())
            ->where('contributions.1.calendar_year_aggregate_cents', 15000)
            ->where('contributions.1.identification_required', false)
            ->where('contributions.1.identification_incomplete', false)
            ->where('contributions.2.id', $danaSecond->getKey())
            ->where('contributions.2.calendar_year_aggregate_cents', 5000)
            ->where('contributions.2.identification_required', false)
            ->where('contributions.2.identification_incomplete', false)
            ->where('contributions.3.id', $danaFirst->getKey())
            ->where('contributions.3.calendar_year_aggregate_cents', 25000)
            ->where('contributions.3.identification_required', true)
            ->where('contributions.3.identification_incomplete', false)
        );
});

test('the form offers the contributors already recorded, by name', function (): void {
    $owner = User::factory()->owner()->create();
    $zoe = Contributor::factory()->create(['name' => 'Zoe Later', 'mailing_address' => '1 Pine Road, Austin, TX 78701']);
    $abe = Contributor::factory()->create(['name' => 'Abe Earlier', 'mailing_address' => '2 Cedar Court, Omaha, NE 68102']);

    $this->actingAs($owner)->get($this->campaignUrl('contributions/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/Create')
            ->where('contributors', [
                ['id' => $abe->getKey(), 'name' => 'Abe Earlier', 'mailing_address' => '2 Cedar Court, Omaha, NE 68102'],
                ['id' => $zoe->getKey(), 'name' => 'Zoe Later', 'mailing_address' => '1 Pine Road, Austin, TX 78701'],
            ])
        );
});

test('a new contributor needs a name and a mailing address, and a contribution an amount and a date', function (): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), [])
        ->assertInvalid([
            'name' => 'The name field is required when no contributor is chosen.',
            'mailing_address' => 'The mailing address field is required when no contributor is chosen.',
            'amount' => 'The amount field is required.',
            'received_on' => 'The date received field is required.',
        ]);

    expect(Contributor::query()->count())->toBe(0);
});

test('every text field refuses more than 255 characters and accepts 255', function (string $field, string $label): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm([$field => str_repeat('a', 256)]))
        ->assertInvalid([$field => "The {$label} field must not be greater than 255 characters."]);

    expect(Contributor::query()->count())->toBe(0);

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm([$field => str_repeat('a', 255)]))
        ->assertValid();

    expect(Contributor::query()->sole()->{$field})->toBe(str_repeat('a', 255));
})->with([
    'name' => ['name', 'name'],
    'mailing address' => ['mailing_address', 'mailing address'],
    'employer' => ['employer', 'employer'],
    'occupation' => ['occupation', 'occupation'],
]);

test('the amount is dollars and cents, more than zero', function (string $amount): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm(['amount' => $amount]))
        ->assertInvalid(['amount' => 'Write the amount in dollars, like 250 or 250.00, more than zero.']);

    expect(Contribution::query()->count())->toBe(0);
})->with(['0', '0.00', '12.345', '-5', 'ten dollars', '10000000']);

test('the date received must fall inside a shipped House cycle and not after today', function (string $receivedOn, string $message): void {
    $this->travelTo('2026-12-01 12:00:00');
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm(['received_on' => $receivedOn]))
        ->assertInvalid(['received_on' => $message]);

    expect(Contribution::query()->count())->toBe(0);
})->with([
    // The day before the 2026 House cycle begins (fec.gov, Election cycle
    // aggregation, read 2026-12-01).
    'before every cycle' => ['2024-11-05', 'No House election cycle this product knows includes that date.'],
    'tomorrow' => ['2026-12-02', 'The date received field must be a date before or equal to today.'],
    'not a date' => ['May first', 'The date received field must match the format Y-m-d.'],
]);

test('a refused write puts none of the contributor\'s disclosures in the application log (deferral 34)', function (): void {
    // Measured by reading the log's bytes before and after, rather than by
    // reading the rules: a write the database refuses is reported with its
    // statement and bindings, so a value longer than the column would reach
    // the log through the exception. The form refuses first, so nothing does.
    $owner = User::factory()->owner()->create();
    // The path the channel writes to, not storage_path(): inside a campaign,
    // tenancy re-roots storage_path() under the campaign's own directory,
    // while the log channel's path was fixed when the configuration loaded.
    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    $needle = 'needle-'.Str::random(12);
    $tooLong = fn (string $field): string => $field.'-'.$needle.str_repeat('x', 256);

    $response = $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm([
        'name' => $tooLong('name'),
        'mailing_address' => $tooLong('address'),
        'employer' => $tooLong('employer'),
        'occupation' => $tooLong('occupation'),
    ]));

    // The instrument checked against a write it must see, so that an empty
    // reading is not a log nobody writes to.
    $canary = 'canary-'.Str::random(12);
    Log::info($canary);

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    // The log is asserted before the response, so that a form which let the
    // value through is reported by what reached the log, not stopped first by
    // the missing validation error.
    expect($appended)->toContain($canary)
        ->and($appended)->not->toContain($needle)
        ->and(Contributor::query()->count())->toBe(0);

    $response->assertInvalid(['name', 'mailing_address', 'employer', 'occupation']);
});

test('recording a contribution writes no audit entry (deferral 10)', function (): void {
    // D-101 left an AuditEvent per contribution out, so ordinary work does not
    // grow the trail. The owner's own registration is the entry the trail
    // already holds, which shows the count is read from the table the
    // observer writes.
    $owner = User::factory()->owner()->create();
    $before = AuditEntry::query()->count();

    $this->actingAs($owner)->post($this->campaignUrl('contributions'), contributionForm())
        ->assertRedirect(route('contributions.index'));

    expect($before)->toBeGreaterThan(0)
        ->and(Contribution::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
