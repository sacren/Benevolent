<?php

declare(strict_types=1);

use App\Donations\ReportType;
use App\Models\AuditEntry;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\FollowUpRequest;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * An owner records what a donor supplied and when it arrived (D-121): as a
 * dated record of its own, with the contributor's columns left as first
 * recorded (D-123); one field alone, or a refusal that supplies nothing
 * (D-124); the occupation and employer only, and only where the contributor's
 * own is missing (D-126).
 *
 * What the list must then keep and say: the follow-up's history (D-123), a
 * follow-up answered before it was asked (D-130), and a report filed before
 * the information arrived (D-125), whose four conditions are proven in
 * tests/Unit/Donations/LateInformationTest.php. Nothing here is legal advice.
 */

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
    $this->owner = User::factory()->owner()->create();
    $this->donor = Contributor::factory()->create(['employer' => null, 'occupation' => null]);
    // $250, received 2026-03-02, so a follow-up is owed by 2026-04-01.
    $this->gift = Contribution::factory()->for($this->donor)->create(['amount_cents' => 25000, 'received_on' => '2026-03-02']);

    // One contribution as the list shows it to an owner.
    $this->listed = fn (Contribution $contribution): array => collect(
        $this->actingAs($this->owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions'),
    )->firstWhere('id', $contribution->getKey());
});

/**
 * An answer as the form posts it. The refusal box, left unticked, sends
 * nothing.
 *
 * @param  array<string, string|null>  $overrides
 * @return array<string, string|null>
 */
function answerForm(array $overrides = []): array
{
    return ['received_on' => '2026-03-15', 'occupation' => 'Nurse', 'employer' => 'Riverside Hospital', ...$overrides];
}

test('an owner records an answer, and the contributor\'s own columns stay as first recorded', function (): void {
    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), answerForm())
        ->assertRedirect(route('contributions.index'));

    $answer = ContributorAnswer::query()->sole();

    expect($answer->contributor->is($this->donor))->toBeTrue()
        ->and($answer->received_on->toDateString())->toBe('2026-03-15')
        ->and($answer->declined)->toBeFalse()
        ->and($answer->occupation)->toBe('Nurse')
        ->and($answer->employer)->toBe('Riverside Hospital')
        ->and($this->donor->fresh()->occupation)->toBeNull()
        ->and($this->donor->fresh()->employer)->toBeNull();

    $row = ($this->listed)($this->gift);

    expect($row['contributor']['occupation'])->toBe('Nurse')
        ->and($row['contributor']['employer'])->toBe('Riverside Hospital')
        ->and($row['identification_incomplete'])->toBeFalse()
        ->and($row['contributor']['answers'])->toBe([[
            'id' => $answer->getKey(),
            'received_on' => '2026-03-15',
            'declined' => false,
            'occupation' => 'Nurse',
            'employer' => 'Riverside Hospital',
        ]]);
});

test('one field supplied is recorded alone, and the other stays missing', function (string $given, string $missing): void {
    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), answerForm([$missing => '']))
        ->assertRedirect(route('contributions.index'));

    $row = ($this->listed)($this->gift);

    expect(ContributorAnswer::query()->sole()->getAttribute($missing))->toBeNull()
        ->and($row['contributor'][$given])->not->toBeNull()
        ->and($row['contributor'][$missing])->toBeNull()
        ->and($row['identification_incomplete'])->toBeTrue()
        // Not a complete answer, so the follow-up is not answered.
        ->and($row['follow_up'])->toBe('missed');
})->with([['occupation', 'employer'], ['employer', 'occupation']]);

test('a refusal is recorded with its date and supplies nothing', function (): void {
    $before = ($this->listed)($this->gift);

    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), ['received_on' => '2026-03-15', 'declined' => '1'])
        ->assertRedirect(route('contributions.index'));

    $answer = ContributorAnswer::query()->sole();
    $after = ($this->listed)($this->gift);

    expect($answer->declined)->toBeTrue()
        ->and($after['contributor']['answers'][0]['declined'])->toBeTrue()
        ->and($after['identification_incomplete'])->toBeTrue()
        ->and($after['follow_up'])->toBe($before['follow_up'])
        ->and($after['contributor']['occupation'])->toBeNull();
});

test('a refusal beside a disclosure is refused, and so is an answer that says nothing', function (array $form, string $field): void {
    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), $form)
        ->assertInvalid([$field]);

    expect(ContributorAnswer::query()->count())->toBe(0);
})->with([
    'declined, with an employer' => [['received_on' => '2026-03-15', 'declined' => '1', 'employer' => 'Riverside Hospital'], 'declined'],
    'declined, with an occupation' => [['received_on' => '2026-03-15', 'declined' => '1', 'occupation' => 'Nurse'], 'declined'],
    'nothing at all' => [['received_on' => '2026-03-15', 'occupation' => '', 'employer' => ' '], 'occupation'],
]);

test('the later answer stands and both are kept, whichever was typed first', function (): void {
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-04-20', 'occupation' => 'Head nurse', 'employer' => null]);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-03-15', 'occupation' => 'Nurse', 'employer' => 'Riverside Hospital']);

    $contributor = ($this->listed)($this->gift)['contributor'];

    // The later one gave no employer, so the earlier one's still stands.
    expect($contributor['occupation'])->toBe('Head nurse')
        ->and($contributor['employer'])->toBe('Riverside Hospital')
        ->and(array_column($contributor['answers'], 'received_on'))->toBe(['2026-03-15', '2026-04-20']);
});

test('an answer cannot change what the contributor gave when recorded', function (string $own, string $missing): void {
    $donor = Contributor::factory()->create([$own => 'As first given', $missing => null]);
    Contribution::factory()->for($donor)->create(['received_on' => '2026-03-02']);
    $store = $this->campaignUrl('contributors/'.$donor->getKey().'/answers');

    $this->actingAs($this->owner)->post($store, answerForm())->assertInvalid([$own])->assertValid([$missing]);

    expect(ContributorAnswer::query()->count())->toBe(0);

    $this->actingAs($this->owner)->post($store, answerForm([$own => '']))->assertRedirect(route('contributions.index'));

    expect(ContributorAnswer::query()->count())->toBe(1)
        ->and($donor->fresh()->getAttribute($own))->toBe('As first given');
})->with([['occupation', 'employer'], ['employer', 'occupation']]);

test('nothing is recorded for a contributor who gave both, a refusal included', function (array $form): void {
    $donor = Contributor::factory()->create();
    Contribution::factory()->for($donor)->create(['received_on' => '2026-03-02']);

    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$donor->getKey().'/answers'), $form)
        ->assertInvalid(['contributor']);

    expect(ContributorAnswer::query()->count())->toBe(0);
})->with([
    'an answer' => [['received_on' => '2026-03-15', 'occupation' => 'Nurse', 'employer' => 'Riverside Hospital']],
    'a refusal' => [['received_on' => '2026-03-15', 'declined' => '1']],
]);

test('an answer dated before the donor\'s first contribution or after today is refused, and one on either day is recorded', function (string $receivedOn, bool $recorded): void {
    // A later contribution too, so a bound read from the latest one fails.
    Contribution::factory()->for($this->donor)->create(['received_on' => '2026-05-01']);

    $response = $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), answerForm(['received_on' => $receivedOn]));

    $recorded ? $response->assertRedirect(route('contributions.index')) : $response->assertInvalid(['received_on']);

    expect(ContributorAnswer::query()->count())->toBe($recorded ? 1 : 0);
})->with([
    'the day before the first contribution' => ['2026-03-01', false],
    'the day of the first contribution' => ['2026-03-02', true],
    'today' => ['2026-06-15', true],
    'tomorrow' => ['2026-06-16', false],
    'not a date' => ['March', false],
]);

test('a follow-up and its requests read the same before and after an answer', function (string $requestedOn, bool $met): void {
    // The answer arrives after the thirtieth day where the request came late,
    // so neither verdict is D-130's.
    $request = FollowUpRequest::factory()->for($this->gift)->create(['requested_on' => $requestedOn]);
    $before = ($this->listed)($this->gift);

    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), answerForm(['received_on' => '2026-04-02']))
        ->assertRedirect(route('contributions.index'));
    $after = ($this->listed)($this->gift);

    expect($before['follow_up'])->toBe($met ? 'met' : 'missed')
        ->and($after['follow_up'])->toBe($before['follow_up'])
        ->and($after['follow_up_due_by'])->toBe('2026-04-01')
        ->and($after['follow_up_requests'])->toBe($before['follow_up_requests'])
        ->and($after['follow_up_requests'][0]['id'])->toBe($request->getKey())
        ->and($after['follow_up_requests'][0]['meets_rule'])->toBe($met)
        // The answer did arrive: only the history stood still.
        ->and($before['identification_incomplete'])->toBeTrue()
        ->and($after['identification_incomplete'])->toBeFalse();
})->with([
    'a request that met the rule' => ['2026-03-10', true],
    'a late request' => ['2026-04-02', false],
]);

test('a complete answer before any request reads answered, complete only once both fields arrived', function (string $employerArrived, string $status): void {
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-03-05', 'occupation' => 'Nurse', 'employer' => null]);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => $employerArrived, 'occupation' => null, 'employer' => 'Riverside Hospital']);
    // A later correction completes nothing: the information was already here.
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-05-20', 'occupation' => 'Head nurse', 'employer' => 'Riverside Hospital']);

    expect(($this->listed)($this->gift)['follow_up'])->toBe($status);
})->with([
    'the thirtieth day' => ['2026-04-01', 'answered'],
    'the thirty-first day' => ['2026-04-02', 'missed'],
]);

test('a contribution received after the answer owes no follow-up, and one received the same day reads answered', function (string $receivedOn, string $status): void {
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-03-15']);
    $contribution = Contribution::factory()->for($this->donor)->create(['amount_cents' => 1000, 'received_on' => $receivedOn]);
    // Another donor, over the line and never asked: one person's answer must
    // not supply another's.
    $other = Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null, 'occupation' => null]))
        ->create(['amount_cents' => 25000, 'received_on' => $receivedOn]);

    expect(($this->listed)($contribution)['follow_up'])->toBe($status)
        ->and(($this->listed)($other)['follow_up'])->toBe('missed');
})->with([
    'the same day' => ['2026-03-15', 'answered'],
    'the day after' => ['2026-03-16', 'not_owed'],
]);

test('the list names the report that was filed before the information arrived', function (): void {
    ReportFiling::factory()->create(['report_type' => ReportType::YearEnd, 'close_of_books' => '2025-12-31', 'filed_on' => '2026-01-31']);
    ReportFiling::factory()->create(['report_type' => ReportType::AprilQuarterly, 'close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);
    // Below the line when it was received, so it was not itemized.
    $small = Contribution::factory()->for($this->donor)->create(['amount_cents' => 5000, 'received_on' => '2026-02-01']);
    // Itemized, and no recorded report covers it.
    $uncovered = Contribution::factory()->for($this->donor)->create(['amount_cents' => 1000, 'received_on' => '2026-04-01']);

    expect(($this->listed)($this->gift)['filed_before_answer'])->toBeNull();

    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-04-10', 'occupation' => 'Nurse', 'employer' => null]);
    ContributorAnswer::factory()->for($this->donor)->declined()->create(['received_on' => '2026-04-18']);

    // The first arrived before the filing and the refusal supplied nothing.
    expect(($this->listed)($this->gift)['filed_before_answer'])->toBeNull();

    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-04-20', 'occupation' => null, 'employer' => 'Riverside Hospital']);

    expect(($this->listed)($this->gift)['filed_before_answer'])->toBe([
        'report_type' => 'april_quarterly',
        'filed_on' => '2026-04-15',
        'arrived_on' => ['2026-04-20'],
        'amended_on' => [],
    ])->and(($this->listed)($small)['filed_before_answer'])->toBeNull()
        ->and(($this->listed)($uncovered)['filed_before_answer'])->toBeNull();
});

test('a contribution complete when it was received is not affected by a later correction', function (): void {
    ReportFiling::factory()->create(['report_type' => ReportType::AprilQuarterly, 'close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-03-10']);
    $complete = Contribution::factory()->for($this->donor)->create(['amount_cents' => 1000, 'received_on' => '2026-03-20']);
    ContributorAnswer::factory()->for($this->donor)->create(['received_on' => '2026-05-01']);

    expect(($this->listed)($complete)['filed_before_answer'])->toBeNull()
        // The one that lacked them was disclosed with the first answer, and
        // what it was disclosed with has since changed.
        ->and(($this->listed)($this->gift)['filed_before_answer']['arrived_on'])->toBe(['2026-05-01']);
});

test('the form names the contributor, what is missing and the earliest day an answer can carry', function (): void {
    $donor = Contributor::factory()->create(['name' => 'Quinn Follow', 'occupation' => 'Teacher', 'employer' => null]);
    Contribution::factory()->for($donor)->create(['received_on' => '2026-05-01']);
    Contribution::factory()->for($donor)->create(['received_on' => '2026-02-01']);

    $this->actingAs($this->owner)
        ->get($this->campaignUrl('contributors/'.$donor->getKey().'/answers/create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('contributors/answers/Create')
            ->where('contributor', [
                'id' => $donor->getKey(),
                'name' => 'Quinn Follow',
                'missing' => ['employer'],
                'first_received_on' => '2026-02-01',
            ]));
});

test('the list runs no more queries for more donors who answered', function (): void {
    $queries = function (): int {
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        ($this->listed)($this->gift);

        return count(DB::connection('tenant')->getQueryLog());
    };
    ContributorAnswer::factory()->for($this->donor)->create();
    ReportFiling::factory()->create(['close_of_books' => '2026-03-31', 'filed_on' => '2026-04-15']);
    $one = $queries();

    foreach (range(1, 5) as $ignored) {
        $donor = Contributor::factory()->create(['employer' => null, 'occupation' => null]);
        Contribution::factory()->for($donor)->create(['amount_cents' => 25000, 'received_on' => '2026-03-02']);
        ContributorAnswer::factory()->for($donor)->create(['received_on' => '2026-05-01']);
    }

    expect($queries())->toBe($one);
});

test('each disclosure refuses more than 255 characters and accepts 255', function (string $field): void {
    $store = $this->campaignUrl('contributors/'.$this->donor->getKey().'/answers');

    $this->actingAs($this->owner)->post($store, answerForm([$field => str_repeat('a', 256)]))->assertInvalid([$field]);
    $this->actingAs($this->owner)->post($store, answerForm([$field => str_repeat('a', 255)]))->assertRedirect(route('contributions.index'));

    expect(ContributorAnswer::query()->count())->toBe(1);
})->with(['occupation', 'employer']);

test('a refused answer puts neither disclosure in the application log (deferral 34)', function (string $spoiler, string $field): void {
    // Each spoiler is a value PostgreSQL refuses, and Laravel reports a
    // refused statement with its bindings: the form must refuse it first.
    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;
    $occupation = 'needle-'.Str::random(12);
    $employer = 'needle-'.Str::random(12);
    $form = answerForm(['occupation' => $occupation, 'employer' => $employer]);
    $form[$field] .= $spoiler;

    $response = $this->actingAs($this->owner)->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), $form);

    $canary = 'canary-'.Str::random(12);
    Log::info($canary);
    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    expect($appended)->toContain($canary)
        ->and($appended)->not->toContain($occupation)
        ->and($appended)->not->toContain($employer)
        ->and(ContributorAnswer::query()->count())->toBe(0);

    $response->assertInvalid([$field]);
})->with([
    'too long' => [str_repeat('x', 256)],
    'a null byte' => ["\0x"],
    'not UTF-8' => ["\xFFx"],
])->with(['occupation', 'employer']);

test('an answer the database fails to store puts neither disclosure in the application log (deferral 34)', function (): void {
    // What no form can refuse first: the statement itself fails. Laravel
    // writes a failed statement's bindings into its message unless the
    // connection masks them (config/database.php), and a campaign's connection
    // is made from that one.
    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;
    $occupation = 'needle-'.Str::random(12);
    $employer = 'needle-'.Str::random(12);
    Schema::connection('tenant')->drop('contributor_answers');

    $response = $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), answerForm(['occupation' => $occupation, 'employer' => $employer]));

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    // The failure is still reported, with its statement: only the values go.
    expect($appended)->toContain('insert into "contributor_answers"')
        ->and($appended)->not->toContain($occupation)
        ->and($appended)->not->toContain($employer);

    $response->assertServerError();
});

test('recording an answer writes no audit entry (D-127, deferral 10)', function (): void {
    $before = AuditEntry::query()->count();

    $this->actingAs($this->owner)
        ->post($this->campaignUrl('contributors/'.$this->donor->getKey().'/answers'), answerForm())
        ->assertRedirect(route('contributions.index'));

    expect($before)->toBeGreaterThan(0)
        ->and(ContributorAnswer::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($before);
});
