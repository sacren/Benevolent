<?php

declare(strict_types=1);

use App\Blasts\BlastStatus;
use App\Models\Blast;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\FollowUpRequest;
use App\Models\Supporter;
use App\Models\SupporterImport;
use App\Models\User;
use App\Supporters\ImportStatus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * The page an operator lands on: what is waiting for them, what stopped, and
 * where the supporter list stands (D-132 to D-136).
 *
 * **Every number here is also stated by the page that owns it**, so wherever
 * one can be read from both, the test reads both from the same fixtures, and
 * the fixtures are ones on which a second way of counting would differ: a
 * follow-up owed by the election cycle's total and not the calendar year's, a
 * list whose file is gone, a bounced supporter beside a subscribed one.
 *
 * Today is 2026-06-15 throughout, so 2026-05-16 is thirty days ago and
 * 2026-05-15 is thirty-one.
 */

beforeEach(function (): void {
    $this->travelTo('2026-06-15 12:00:00');
});

/**
 * A contribution lacking its donor's employer, over $200 on its own.
 */
function contributionLackingEmployer(string $receivedOn): Contribution
{
    return Contribution::factory()
        ->for(Contributor::factory()->create(['employer' => null, 'occupation' => 'Teacher']))
        ->create(['amount_cents' => 25000, 'received_on' => $receivedOn]);
}

/**
 * An uploaded list in this state. `status`, `finished_at` and the times are
 * not fillable, so they are forced as the import job forces them.
 *
 * @param  array<string, mixed>  $overrides
 */
function uploadedList(ImportStatus $status, array $overrides = []): SupporterImport
{
    $import = (new SupporterImport)->forceFill([
        'original_filename' => 'list.csv',
        'stored_path' => 'imports/list.csv',
        'headers' => ['email'],
        'status' => $status,
        ...$overrides,
    ]);
    $import->save();

    return $import;
}

/**
 * One part of the dashboard's data, as this operator is sent it.
 */
function dashboardPart(TestCase $test, string $url, User $operator, string $part): mixed
{
    return $test->actingAs($operator)->get($url)->assertOk()->inertiaProps($part);
}

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('the due follow-ups are the ones the contributions page calls due, on both sides of the thirtieth day', function (): void {
    $owner = User::factory()->owner()->create();

    // Thirty days ago is still due, today being the last day; thirty-one is missed.
    contributionLackingEmployer('2026-05-16');
    contributionLackingEmployer('2026-05-15');
    contributionLackingEmployer('2026-06-15');

    // Owed by the election cycle's total, $250, and not the calendar year's $100.
    $acrossTheYear = Contributor::factory()->create(['employer' => null]);
    Contribution::factory()->for($acrossTheYear)->create(['amount_cents' => 15000, 'received_on' => '2025-10-01']);
    Contribution::factory()->for($acrossTheYear)->create(['amount_cents' => 10000, 'received_on' => '2026-06-01']);

    // Recent and not due: requested, answered, nothing missing, and not over $200.
    $requested = contributionLackingEmployer('2026-06-02');
    FollowUpRequest::factory()->for($requested)->create();
    $answered = contributionLackingEmployer('2026-06-03');
    ContributorAnswer::factory()->for($answered->contributor)->create(['received_on' => '2026-06-10', 'occupation' => null]);
    Contribution::factory()->create(['amount_cents' => 25000, 'received_on' => '2026-06-04']);
    Contribution::factory()->for(Contributor::factory()->create(['employer' => null]))->create(['amount_cents' => 20000, 'received_on' => '2026-06-05']);

    $listed = collect($this->actingAs($owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions'));
    $due = $listed->where('follow_up', 'due');

    expect($listed->countBy('follow_up')->sortKeys()->all())->toBe(['answered' => 1, 'due' => 3, 'met' => 1, 'missed' => 1, 'not_owed' => 3])
        ->and(dashboardPart($this, $this->campaignUrl('dashboard'), $owner, 'followUps'))
        ->toBe(['due' => 3, 'nearest_due_by' => '2026-06-15'])
        ->toBe(['due' => $due->count(), 'nearest_due_by' => $due->min('follow_up_due_by')]);
});

test('the dashboard and the contributions page agree after a date is corrected across the thirtieth day, either way', function (): void {
    $owner = User::factory()->owner()->create();
    $missed = contributionLackingEmployer('2026-05-15');
    $due = contributionLackingEmployer('2026-05-16');
    $read = fn (): array => [
        dashboardPart($this, $this->campaignUrl('dashboard'), $owner, 'followUps'),
        collect($this->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions'))->where('follow_up', 'due')->pluck('id')->all(),
    ];

    expect($read())->toBe([['due' => 1, 'nearest_due_by' => '2026-06-15'], [$due->getKey()]]);

    $missed->correct(25000, '2026-05-20');

    expect($read())->toBe([['due' => 2, 'nearest_due_by' => '2026-06-15'], [$missed->getKey(), $due->getKey()]]);

    $due->correct(25000, '2026-05-15');

    expect($read())->toBe([['due' => 1, 'nearest_due_by' => '2026-06-19'], [$missed->getKey()]]);
});

test('a follow-up leaves the dashboard when its request is recorded, and when its last day has passed', function (): void {
    $owner = User::factory()->owner()->create();
    $contribution = contributionLackingEmployer('2026-05-16');
    contributionLackingEmployer('2026-05-17');
    $url = $this->campaignUrl('dashboard');

    expect(dashboardPart($this, $url, $owner, 'followUps'))->toBe(['due' => 2, 'nearest_due_by' => '2026-06-15']);

    $this->actingAs($owner)->post($this->campaignUrl("contributions/{$contribution->getKey()}/follow-ups"), [
        'requested_on' => '2026-06-15',
        'method' => 'email',
        'memo' => '',
    ])->assertSessionHasNoErrors();

    expect(dashboardPart($this, $url, $owner, 'followUps'))->toBe(['due' => 1, 'nearest_due_by' => '2026-06-16']);

    $this->travelTo('2026-06-17 00:00:00');

    expect(dashboardPart($this, $url, $owner, 'followUps'))->toBe(['due' => 0, 'nearest_due_by' => null]);
});

test('no contribution older than thirty days is asked the follow-up rule', function (): void {
    // Asking reads the requests made for a contribution, so which requests are
    // read says which contributions were asked. The page's time follows from it.
    $owner = User::factory()->owner()->create();
    $old = FollowUpRequest::factory()->for(contributionLackingEmployer('2026-05-15'))->create();
    $recent = FollowUpRequest::factory()->for(contributionLackingEmployer('2026-05-16'))->create();
    $read = [];
    FollowUpRequest::retrieved(function (FollowUpRequest $request) use (&$read): void {
        $read[] = $request->getKey();
    });

    dashboardPart($this, $this->campaignUrl('dashboard'), $owner, 'followUps');

    expect($read)->toBe([$recent->getKey()])->not->toContain($old->getKey());
});

test('a staff operator is sent nothing about contributions, from the campaign whose owner is', function (): void {
    // Fixed names, and a donor's that Faker cannot give an operator, whose own
    // name is in the data of every page.
    $contribution = contributionLackingEmployer('2026-06-01');
    $contribution->correct(25137, '2026-06-01');
    $contribution->contributor->update(['name' => 'Donorname Quillfeather']);
    $url = $this->campaignUrl('dashboard');

    $owners = $this->actingAs(User::factory()->owner()->create(['name' => 'Owner One', 'email' => 'owner@example.com']))->get($url)->assertOk()->inertiaProps();
    $staffs = $this->actingAs(User::factory()->create(['name' => 'Staff Two', 'email' => 'staff@example.com']))->get($url)->assertOk()->inertiaProps();

    expect($owners)->toHaveKeys(['supporters', 'blasts', 'imports', 'followUps'])
        ->and($staffs)->toHaveKeys(['supporters', 'blasts', 'imports'])->not->toHaveKey('followUps')
        ->and(json_encode($staffs))->not->toContain('followUps')->not->toContain('due_by')->not->toContain('25137')->not->toContain('Quillfeather')
        // Neither role is sent the donor: a follow-up is a number and a day.
        ->and(json_encode($owners))->toContain('nearest_due_by')->not->toContain('25137')->not->toContain('Quillfeather');
});

test('the messages waiting are those the blasts page shows queued or sending, oldest first', function (): void {
    $staff = User::factory()->create();
    Blast::factory()->create(['subject' => 'A draft']);
    Blast::factory()->sent()->create(['subject' => 'Gone out']);
    Blast::factory()->failed()->create(['subject' => 'Stopped']);
    $queued = Blast::factory()->queued()->create(['subject' => 'In the queue', 'queued_at' => '2026-06-15 11:30:00']);
    $sending = Blast::factory()->sending()->create(['subject' => 'Going out', 'queued_at' => '2026-06-15 11:00:00']);

    $waiting = dashboardPart($this, $this->campaignUrl('dashboard'), $staff, 'blasts.waiting');
    $listed = collect($this->actingAs($staff)->get($this->campaignUrl('blasts'))->assertOk()->inertiaProps('blasts'));

    expect($waiting)->toBe([
        ['id' => $sending->getKey(), 'subject' => 'Going out', 'status' => 'sending', 'queued_at' => '2026-06-15T11:00:00.000000Z'],
        ['id' => $queued->getKey(), 'subject' => 'In the queue', 'status' => 'queued', 'queued_at' => '2026-06-15T11:30:00.000000Z'],
    ])
        ->and($listed)->toHaveCount(5)
        ->and(collect($waiting)->pluck('id')->sort()->values()->all())
        ->toBe($listed->whereIn('status', ['queued', 'sending'])->pluck('id')->sort()->values()->all());

    $sending->forceFill(['status' => BlastStatus::Sent, 'finished_at' => now()])->save();

    expect(array_column(dashboardPart($this, $this->campaignUrl('dashboard'), $staff, 'blasts.waiting'), 'id'))->toBe([$queued->getKey()]);
});

test('the uploaded lists waiting are those not finished, but one awaiting its columns only while its file is held', function (): void {
    Storage::fake('local');
    $staff = User::factory()->create();
    $held = uploadedList(ImportStatus::AwaitingMapping, ['original_filename' => 'held.csv', 'created_at' => '2026-06-09 12:00:00']);
    uploadedList(ImportStatus::AwaitingMapping, ['original_filename' => 'gone.csv', 'created_at' => '2026-06-07 12:00:00']);
    $pending = uploadedList(ImportStatus::Pending, ['created_at' => '2026-06-14 12:00:00']);
    // Started while its file was held, so it still ends by itself.
    $running = uploadedList(ImportStatus::Running, ['created_at' => '2026-06-15 11:00:00', 'stored_path' => null]);
    uploadedList(ImportStatus::Completed, ['finished_at' => now()]);
    uploadedList(ImportStatus::Failed, ['finished_at' => now()]);
    $url = $this->campaignUrl('dashboard');

    expect(array_column(dashboardPart($this, $url, $staff, 'imports.waiting'), 'original_filename'))->toContain('gone.csv');

    // The daily prune is what takes the file, and so what takes the list off.
    $this->artisan('supporters:prune-import-files')->assertSuccessful();

    expect(dashboardPart($this, $url, $staff, 'imports.waiting'))->toBe([
        ['id' => $held->getKey(), 'original_filename' => 'held.csv', 'status' => 'awaiting_mapping', 'created_at' => '2026-06-09T12:00:00.000000Z'],
        ['id' => $pending->getKey(), 'original_filename' => 'list.csv', 'status' => 'pending', 'created_at' => '2026-06-14T12:00:00.000000Z'],
        ['id' => $running->getKey(), 'original_filename' => 'list.csv', 'status' => 'running', 'created_at' => '2026-06-15T11:00:00.000000Z'],
    ]);
});

test('a stopped message or list is shown apart for thirty days, without its error text', function (): void {
    $staff = User::factory()->create();
    $reason = ['failure_reason' => 'SQLSTATE[08006] the reason recorded'];
    $lastDay = '2026-05-16 12:00:00';
    $tooOld = '2026-05-16 11:59:59';
    $blast = Blast::factory()->failed()->create(['subject' => 'Stopped', 'finished_at' => $lastDay]);
    $blast->forceFill($reason)->save();
    Blast::factory()->failed()->create(['finished_at' => $tooOld]);
    Blast::factory()->sent()->create();
    $import = uploadedList(ImportStatus::Failed, ['finished_at' => $lastDay, ...$reason]);
    uploadedList(ImportStatus::Failed, ['finished_at' => $tooOld]);
    uploadedList(ImportStatus::Completed, ['finished_at' => now()]);

    $props = $this->actingAs($staff)->get($this->campaignUrl('dashboard'))->assertOk()->inertiaProps();

    expect($props['blasts'])->toBe(['waiting' => [], 'stopped' => [
        ['id' => $blast->getKey(), 'subject' => 'Stopped', 'finished_at' => '2026-05-16T12:00:00.000000Z'],
    ]])
        ->and($props['imports'])->toBe(['waiting' => [], 'stopped' => [
            ['id' => $import->getKey(), 'original_filename' => 'list.csv', 'finished_at' => '2026-05-16T12:00:00.000000Z'],
        ]])
        ->and(json_encode($props))->not->toContain('SQLSTATE');
});

test('the supporter list is counted as a message and the list itself count it', function (): void {
    $staff = User::factory()->create();
    Supporter::factory()->count(4)->create();
    Supporter::factory()->unsubscribed()->count(3)->create();
    Supporter::factory()->bounced()->count(2)->create();
    $unaimed = Blast::factory()->create();

    $supporters = dashboardPart($this, $this->campaignUrl('dashboard'), $staff, 'supporters');

    expect($supporters)->toBe(['mailable' => 4, 'unsubscribed' => 3, 'bounced' => 2])
        ->and($supporters['mailable'])->toBe($this->get($this->campaignUrl("blasts/{$unaimed->getKey()}/edit"))->inertiaProps('audienceSize'))
        ->and(array_sum($supporters))->toBe($this->get($this->campaignUrl('supporters'))->inertiaProps('supporters.total'));
});

test('an empty campaign has nothing waiting, for either role', function (): void {
    $nothing = ['supporters' => ['mailable' => 0, 'unsubscribed' => 0, 'bounced' => 0], 'blasts' => ['waiting' => [], 'stopped' => []], 'imports' => ['waiting' => [], 'stopped' => []]];
    $url = $this->campaignUrl('dashboard');

    $owners = $this->actingAs(User::factory()->owner()->create())->get($url)->assertOk()->inertiaProps();
    $staffs = $this->actingAs(User::factory()->create())->get($url)->assertOk()->inertiaProps();

    expect($owners)->toMatchArray([...$nothing, 'followUps' => ['due' => 0, 'nearest_due_by' => null]])
        ->and($staffs)->toMatchArray($nothing);
});
