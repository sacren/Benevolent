<?php

declare(strict_types=1);

use App\Donations\FollowUpMethod;
use App\Models\AuditEntry;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\FollowUpRequest;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * An owner records a best-efforts follow-up request made for a contribution,
 * and the list shows when one is due and whether one met the rule (D-113:
 * "recorded only (no mail)"). The rule's own boundaries are proven in
 * tests/Unit/Donations/BestEffortsFollowUpTest.php; here the fixtures sit on
 * both sides of what only the form and the page decide: which dates can have
 * happened, which method needs what, and which contribution owes a request at
 * all.
 *
 * Which contribution owes one is read from the House election cycle's total:
 * "For each contribution received aggregating in excess of $200 per calendar
 * year (or per election cycle, in the case of an authorized committee) which
 * lacks required contributor information" (11 CFR 104.7(b)(2), read
 * 2026-12-25), and the fec.gov best-efforts page's section "Candidate
 * committees" says "more than $200 during the election cycle" (D-122). The
 * calendar year decides only what the records must identify (11 CFR
 * 102.9(a)(2)), so the fixtures that name a window put the two in disagreement,
 * in both directions. Nothing here is legal advice.
 */

/**
 * A contribution that owes a follow-up: $250 from a contributor with no
 * employer, received 2026-03-02, so its request is due by 2026-04-01.
 */
function contributionOwingFollowUp(): Contribution
{
    $contributor = Contributor::factory()->create(['employer' => null, 'occupation' => 'Teacher']);

    return Contribution::factory()->for($contributor)->create(['amount_cents' => 25000, 'received_on' => '2026-03-02']);
}

/**
 * A follow-up request as the form posts it.
 *
 * @param  array<string, string|int|null>  $overrides
 * @return array<string, string|int|null>
 */
function followUpForm(array $overrides = []): array
{
    return [
        'requested_on' => '2026-03-10',
        'method' => 'email',
        'memo' => '',
        ...$overrides,
    ];
}

/**
 * What the list and the follow-up form each say a contribution owes. Read from
 * both pages, because they ask the question by separate paths.
 *
 * @return array{list: array{follow_up: string, due_by: string|null}, form_due_by: string|null}
 */
function followUpOnListAndForm(TestCase $test, string $contributionsUrl, User $owner, Contribution $contribution): array
{
    $listed = $test->actingAs($owner)->get($contributionsUrl)->assertOk()->inertiaProps('contributions');
    $row = collect($listed)->firstOrFail('id', $contribution->getKey());

    $form = $test->actingAs($owner)
        ->get($contributionsUrl.'/'.$contribution->getKey().'/follow-ups/create')
        ->assertOk()
        ->inertiaProps('contribution');

    return [
        'list' => ['follow_up' => $row['follow_up'], 'due_by' => $row['follow_up_due_by']],
        'form_due_by' => $form['follow_up_due_by'],
    ];
}

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
});

test('an owner records a follow-up request made by telephone, with its memorandum', function (): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm([
            'method' => 'telephone',
            'memo' => 'Called; asked for employer; will reply by mail.',
        ]))
        ->assertRedirect(route('contributions.index'));

    $request = FollowUpRequest::query()->sole();

    expect($request->contribution_id)->toBe($contribution->getKey())
        ->and($request->requested_on->format('Y-m-d'))->toBe('2026-03-10')
        ->and($request->method)->toBe(FollowUpMethod::Telephone)
        ->and($request->envelope_enclosed)->toBeNull()
        ->and($request->memo)->toBe('Called; asked for employer; will reply by mail.');
});

test('a mailed request records whether the envelope was enclosed, and one without it is recorded rather than refused', function (?string $enclosed, bool $stored): void {
    // D-113: a mailed request without an envelope did happen, so it is kept and
    // shown as not meeting the rule. Refusing it would hide a true request.
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm([
            'method' => 'mail',
            'envelope_enclosed' => $enclosed,
        ]))
        ->assertRedirect(route('contributions.index'));

    expect(FollowUpRequest::query()->sole()->envelope_enclosed)->toBe($stored);
})->with([
    'enclosed' => ['1', true],
    'not enclosed (the box left unticked sends nothing)' => [null, false],
]);

test('an envelope is recorded only for a mailed request', function (): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm([
            'method' => 'email',
            'envelope_enclosed' => '1',
        ]))
        ->assertRedirect(route('contributions.index'));

    expect(FollowUpRequest::query()->sole()->envelope_enclosed)->toBeNull();
});

test('a telephone request needs its memorandum, and the others do not', function (): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();
    $url = $this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups');

    $this->actingAs($owner)->post($url, followUpForm(['method' => 'telephone', 'memo' => '']))
        ->assertInvalid(['memo' => 'A request made by telephone must be documented in a memorandum.']);

    expect(FollowUpRequest::query()->count())->toBe(0);

    $this->actingAs($owner)->post($url, followUpForm(['method' => 'email', 'memo' => '']))
        ->assertValid();

    expect(FollowUpRequest::query()->sole()->memo)->toBeNull();
});

test('the memorandum refuses more than 2,000 characters and accepts 2,000', function (): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();
    $url = $this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups');

    $this->actingAs($owner)->post($url, followUpForm(['method' => 'telephone', 'memo' => str_repeat('a', 2001)]))
        ->assertInvalid(['memo' => 'The memorandum field must not be greater than 2000 characters.']);

    expect(FollowUpRequest::query()->count())->toBe(0);

    $this->actingAs($owner)->post($url, followUpForm(['method' => 'telephone', 'memo' => str_repeat('a', 2000)]))
        ->assertValid();

    expect(FollowUpRequest::query()->sole()->memo)->toBe(str_repeat('a', 2000));
});

test('the method is one of the page\'s three ways', function (string $method): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm(['method' => $method]))
        ->assertInvalid(['method']);

    expect(FollowUpRequest::query()->count())->toBe(0);
})->with(['in person', '', 'TELEPHONE']);

test('a request dated before the receipt or after today is refused, because it cannot have happened', function (string $requestedOn, string $message): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm(['requested_on' => $requestedOn]))
        ->assertInvalid(['requested_on' => $message]);

    expect(FollowUpRequest::query()->count())->toBe(0);
})->with([
    'the day before the receipt' => ['2026-03-01', 'The date requested must be on or after the date the contribution was received, 2026-03-02.'],
    'tomorrow' => ['2026-06-16', 'The date requested field must be a date before or equal to today.'],
    'not a date' => ['March tenth', 'The date requested field must match the format Y-m-d.'],
]);

test('a request dated on the receipt or today is recorded, and one after the due date too', function (string $requestedOn): void {
    // The receipt and today are the two edges of what can have happened. A
    // request after the thirtieth day (2026-04-01) did happen as well, so it is
    // recorded and shown late, never refused.
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm(['requested_on' => $requestedOn]))
        ->assertRedirect(route('contributions.index'));

    expect(FollowUpRequest::query()->sole()->requested_on->format('Y-m-d'))->toBe($requestedOn);
})->with(['2026-03-02', '2026-06-15', '2026-04-02']);

test('a follow-up is refused for a contribution that owes none, and recorded for the one beside it that does', function (): void {
    // Two contributors, one either side of the $200 election-cycle threshold
    // and both without an employer, so a form that asked any contribution's
    // question, or none, fails one half. A third gave everything, so its $250
    // owes nothing either.
    $owner = User::factory()->owner()->create();
    $atThreshold = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 20000, 'received_on' => '2026-03-02']);
    $complete = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => 'Riverside Hospital', 'occupation' => 'Nurse']))
        ->create(['amount_cents' => 25000, 'received_on' => '2026-03-02']);
    $owing = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 20001, 'received_on' => '2026-03-02']);

    foreach ([$atThreshold, $complete] as $owesNone) {
        $this->actingAs($owner)
            ->post($this->campaignUrl('contributions/'.$owesNone->getKey().'/follow-ups'), followUpForm())
            ->assertInvalid(['contribution' => 'This contribution owes no follow-up request: its contributor\'s total for the House election cycle is not over $200, or they gave both occupation and employer.']);
    }

    expect(FollowUpRequest::query()->count())->toBe(0);

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$owing->getKey().'/follow-ups'), followUpForm())
        ->assertRedirect(route('contributions.index'));

    expect(FollowUpRequest::query()->sole()->contribution_id)->toBe($owing->getKey());
});

test('the election-cycle total decides that a follow-up is owed, while the calendar-year total decides what must be identified', function (
    string $firstReceivedOn,
    string $secondReceivedOn,
    string $today,
    bool $identificationIncomplete,
    string $followUp,
    ?string $dueBy,
): void {
    // D-122's table: $150, then $100, from a contributor with no employer.
    $this->travelTo($today.' 12:00:00');
    $owner = User::factory()->owner()->create();
    $contributor = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($contributor)->create(['amount_cents' => 15000, 'received_on' => $firstReceivedOn]);
    $second = Contribution::factory()->for($contributor)->create(['amount_cents' => 10000, 'received_on' => $secondReceivedOn]);

    $listed = $this->actingAs($owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions');

    // Newest receipt first, so the second contribution is the first row.
    expect($listed[0]['id'])->toBe($second->getKey())
        ->and($listed[0]['identification_incomplete'])->toBe($identificationIncomplete)
        ->and(followUpOnListAndForm($this, $this->campaignUrl('contributions'), $owner, $second))->toBe([
            'list' => ['follow_up' => $followUp, 'due_by' => $dueBy],
            'form_due_by' => $dueBy,
        ]);
})->with([
    // $250 in the 2026 cycle, $100 in 2026.
    'one cycle, two calendar years' => ['2025-12-01', '2026-02-01', '2026-02-10', false, 'due', '2026-03-03'],
    // $100 in the 2028 cycle, $250 in 2026.
    'one calendar year, two cycles' => ['2026-10-01', '2026-11-10', '2026-11-20', true, 'not_owed', null],
    // $250 in both.
    'one cycle, one calendar year' => ['2026-02-01', '2026-03-01', '2026-03-10', true, 'due', '2026-03-31'],
]);

test('a request is recorded for a contribution over $200 in the election cycle but not in the calendar year, and meets the rule', function (): void {
    $owner = User::factory()->owner()->create();
    $contributor = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($contributor)->create(['amount_cents' => 15000, 'received_on' => '2025-12-01']);
    $second = Contribution::factory()->for($contributor)->create(['amount_cents' => 10000, 'received_on' => '2026-02-01']);

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$second->getKey().'/follow-ups'), followUpForm(['requested_on' => '2026-02-10']))
        ->assertValid()
        ->assertRedirect(route('contributions.index'));

    expect(FollowUpRequest::query()->sole()->contribution_id)->toBe($second->getKey());

    $this->actingAs($owner)->get($this->campaignUrl('contributions'))
        ->assertInertia(fn ($page) => $page
            ->where('contributions.0.id', $second->getKey())
            ->where('contributions.0.follow_up', 'met')
            ->where('contributions.0.follow_up_requests.0.meets_rule', true)
        );
});

test('a request is refused for a contribution over $200 in the calendar year but not in the election cycle', function (): void {
    $this->travelTo('2026-11-20 12:00:00');
    $owner = User::factory()->owner()->create();
    $contributor = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($contributor)->create(['amount_cents' => 15000, 'received_on' => '2026-10-01']);
    $second = Contribution::factory()->for($contributor)->create(['amount_cents' => 10000, 'received_on' => '2026-11-10']);

    $response = $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$second->getKey().'/follow-ups'), followUpForm(['requested_on' => '2026-11-15']));

    expect(FollowUpRequest::query()->count())->toBe(0);
    $response->assertInvalid(['contribution' => 'This contribution owes no follow-up request: its contributor\'s total for the House election cycle is not over $200, or they gave both occupation and employer.']);
});

test('a follow-up is owed over $200 in the election cycle, not at it', function (int $secondCents, string $followUp, ?string $dueBy): void {
    // $150 in 2025 and the rest in 2026, one cycle, so no calendar year is
    // over $200 on either side of the boundary.
    $owner = User::factory()->owner()->create();
    $contributor = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($contributor)->create(['amount_cents' => 15000, 'received_on' => '2025-12-01']);
    $second = Contribution::factory()->for($contributor)->create(['amount_cents' => $secondCents, 'received_on' => '2026-06-01']);

    expect(followUpOnListAndForm($this, $this->campaignUrl('contributions'), $owner, $second))->toBe([
        'list' => ['follow_up' => $followUp, 'due_by' => $dueBy],
        'form_due_by' => $dueBy,
    ]);
})->with([
    '$200.00' => [5000, 'not_owed', null],
    '$200.01' => [5001, 'due', '2026-07-01'],
]);

test('a contribution on the day of the general election joins that cycle\'s total, and one the day after starts the next', function (string $receivedOn, string $followUp, ?string $dueBy): void {
    // $150 on 2026-10-01, then $100: over $200 for 2026 on both days.
    $this->travelTo('2026-11-20 12:00:00');
    $owner = User::factory()->owner()->create();
    $contributor = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($contributor)->create(['amount_cents' => 15000, 'received_on' => '2026-10-01']);
    $second = Contribution::factory()->for($contributor)->create(['amount_cents' => 10000, 'received_on' => $receivedOn]);

    expect(followUpOnListAndForm($this, $this->campaignUrl('contributions'), $owner, $second))->toBe([
        'list' => ['follow_up' => $followUp, 'due_by' => $dueBy],
        'form_due_by' => $dueBy,
    ]);
})->with([
    'election day' => ['2026-11-03', 'due', '2026-12-03'],
    'the day after' => ['2026-11-04', 'not_owed', null],
]);

test('a follow-up is owed when the occupation, the employer or both are missing, and not when both were given', function (?string $occupation, ?string $employer, string $followUp, ?string $dueBy): void {
    // $250 in the 2026 cycle, $100 in 2026.
    $owner = User::factory()->owner()->create();
    $contributor = Contributor::factory()->create(['occupation' => $occupation, 'employer' => $employer]);
    Contribution::factory()->for($contributor)->create(['amount_cents' => 15000, 'received_on' => '2025-12-01']);
    $second = Contribution::factory()->for($contributor)->create(['amount_cents' => 10000, 'received_on' => '2026-06-01']);

    expect(followUpOnListAndForm($this, $this->campaignUrl('contributions'), $owner, $second))->toBe([
        'list' => ['follow_up' => $followUp, 'due_by' => $dueBy],
        'form_due_by' => $dueBy,
    ]);
})->with([
    'occupation missing' => [null, 'Riverside Hospital', 'due', '2026-07-01'],
    'employer missing' => ['Nurse', null, 'due', '2026-07-01'],
    'both missing' => [null, null, 'due', '2026-07-01'],
    'neither missing' => ['Nurse', 'Riverside Hospital', 'not_owed', null],
]);

test('one contributor\'s election-cycle total never makes another\'s contribution owe a follow-up', function (): void {
    // One cycle, two calendar years. The first contributor's $150 and $100
    // come to $250; the second's $150, received between them, is all they gave.
    $owner = User::factory()->owner()->create();
    $over = Contributor::factory()->create(['employer' => null]);
    $under = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($over)->create(['amount_cents' => 15000, 'received_on' => '2025-12-01']);
    $between = Contribution::factory()->for($under)->create(['amount_cents' => 15000, 'received_on' => '2026-05-20']);
    $second = Contribution::factory()->for($over)->create(['amount_cents' => 10000, 'received_on' => '2026-06-01']);

    expect(followUpOnListAndForm($this, $this->campaignUrl('contributions'), $owner, $between))->toBe([
        'list' => ['follow_up' => 'not_owed', 'due_by' => null],
        'form_due_by' => null,
    ])->and(followUpOnListAndForm($this, $this->campaignUrl('contributions'), $owner, $second))->toBe([
        'list' => ['follow_up' => 'due', 'due_by' => '2026-07-01'],
        'form_due_by' => '2026-07-01',
    ]);
});

test('the form names the contribution and when its request is due', function (): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();

    $this->actingAs($owner)->get($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/follow-ups/Create')
            ->where('contribution', [
                'id' => $contribution->getKey(),
                'amount_cents' => 25000,
                'received_on' => '2026-03-02',
                'contributor_name' => $contribution->contributor->name,
                'follow_up_due_by' => '2026-04-01',
            ])
            ->where('methods', ['telephone', 'mail', 'email'])
        );
});

test('the list shows when each contribution\'s follow-up is due, whether one met the rule, and each request recorded', function (): void {
    $owner = User::factory()->owner()->create();

    // Five contributions, four states, from five contributors,
    // so a page that read one contribution's requests for another reports the
    // wrong state. Today is 2026-06-15.
    $met = contributionOwingFollowUp();
    $late = FollowUpRequest::factory()->for($met)->create(['requested_on' => '2026-04-02', 'method' => FollowUpMethod::Email]);
    $timely = FollowUpRequest::factory()->for($met)->create([
        'requested_on' => '2026-03-20',
        'method' => FollowUpMethod::Mail,
        'envelope_enclosed' => true,
        'memo' => 'Form and reply envelope sent.',
    ]);

    // Owed, with only a mailed request that had no envelope, and past its due
    // date: missed.
    $missed = Contribution::factory()
        ->for(Contributor::factory()->create(['occupation' => null]))
        ->create(['amount_cents' => 30000, 'received_on' => '2026-04-01']);
    $noEnvelope = FollowUpRequest::factory()->for($missed)->create([
        'requested_on' => '2026-04-05',
        'method' => FollowUpMethod::Mail,
        'envelope_enclosed' => false,
    ]);

    // Owed, received 2026-06-01, nothing recorded yet: due through 2026-07-01.
    $due = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 50000, 'received_on' => '2026-06-01']);

    // Under the threshold: owes nothing.
    $notOwed = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null]))
        ->create(['amount_cents' => 5000, 'received_on' => '2026-05-01']);

    // Over the threshold, but its contributor gave both: owes nothing either,
    // so a list asking "must it be identified?" rather than "can it not be?"
    // fails here.
    $complete = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => 'Riverside Hospital', 'occupation' => 'Nurse']))
        ->create(['amount_cents' => 40000, 'received_on' => '2026-04-15']);

    $this->actingAs($owner)->get($this->campaignUrl('contributions'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributions/Index')
            ->has('contributions', 5)
            // Newest receipt first.
            ->where('contributions.0.id', $due->getKey())
            ->where('contributions.0.follow_up', 'due')
            ->where('contributions.0.follow_up_due_by', '2026-07-01')
            ->where('contributions.0.follow_up_requests', [])
            ->where('contributions.1.id', $notOwed->getKey())
            ->where('contributions.1.follow_up', 'not_owed')
            ->where('contributions.1.follow_up_due_by', null)
            ->where('contributions.2.id', $complete->getKey())
            ->where('contributions.2.identification_required', true)
            ->where('contributions.2.follow_up', 'not_owed')
            ->where('contributions.2.follow_up_due_by', null)
            ->where('contributions.3.id', $missed->getKey())
            ->where('contributions.3.follow_up', 'missed')
            ->where('contributions.3.follow_up_due_by', '2026-05-01')
            ->where('contributions.3.follow_up_requests', [[
                'id' => $noEnvelope->getKey(),
                'requested_on' => '2026-04-05',
                'method' => 'mail',
                'envelope_enclosed' => false,
                'memo' => null,
                'meets_rule' => false,
            ]])
            ->where('contributions.4.id', $met->getKey())
            ->where('contributions.4.follow_up', 'met')
            ->where('contributions.4.follow_up_due_by', '2026-04-01')
            // In the order they were made, so the timely one comes first.
            ->where('contributions.4.follow_up_requests', [
                [
                    'id' => $timely->getKey(),
                    'requested_on' => '2026-03-20',
                    'method' => 'mail',
                    'envelope_enclosed' => true,
                    'memo' => 'Form and reply envelope sent.',
                    'meets_rule' => true,
                ],
                [
                    'id' => $late->getKey(),
                    'requested_on' => '2026-04-02',
                    'method' => 'email',
                    'envelope_enclosed' => null,
                    'memo' => null,
                    'meets_rule' => false,
                ],
            ])
        );
});

test('a refused follow-up puts none of its memorandum in the application log (deferral 34)', function (): void {
    // Measured by reading the log's bytes before and after, as
    // ContributionRecordingTest does for the contributor's disclosures. The
    // memorandum is free text about a person, and the form refuses it first.
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();
    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    $needle = 'needle-'.Str::random(12);

    $response = $this->actingAs($owner)->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm([
        'method' => 'telephone',
        'memo' => $needle.str_repeat('x', 2001),
    ]));

    $canary = 'canary-'.Str::random(12);
    Log::info($canary);

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    expect($appended)->toContain($canary)
        ->and($appended)->not->toContain($needle)
        ->and(FollowUpRequest::query()->count())->toBe(0);

    $response->assertInvalid(['memo']);
});

test('recording a follow-up writes no audit entry (deferral 10)', function (): void {
    // D-113 follows D-101: no AuditEvent per record, so 10 stays settled.
    $owner = User::factory()->owner()->create();
    $contribution = contributionOwingFollowUp();
    $before = AuditEntry::query()->count();

    $this->actingAs($owner)
        ->post($this->campaignUrl('contributions/'.$contribution->getKey().'/follow-ups'), followUpForm())
        ->assertRedirect(route('contributions.index'));

    expect($before)->toBeGreaterThan(0)
        ->and(FollowUpRequest::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
