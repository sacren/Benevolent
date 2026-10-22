<?php

declare(strict_types=1);

use App\Donations\FollowUpMethod;
use App\Donations\ReportType;
use App\Models\Contribution;
use App\Models\ContributionCorrection;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\FollowUpRequest;
use App\Models\ReportFiling;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * Erasing a contributor (deferral 37): the rows are deleted (D-118) when an
 * owner acts (D-119), and only once the contributor is erasable.
 *
 * A committee keeps its records "for three years from the filing date of the
 * report to which they relate" (fec.gov, Keeping records). Which report that is,
 * and the day after which a contributor may be erased, is
 * App\Donations\RecordRetention's, whose unit test owns the matrix of dates.
 * These tests prove the endpoint applies it to every contribution of the right
 * contributor, and that an erasure leaves the person nowhere in the campaign.
 * Nothing here is legal advice.
 *
 * Two filings throughout: the April quarterly (close of books 2025-03-31, filed
 * 2025-04-15, so kept through 2028-04-15) and the July quarterly (2025-06-30,
 * filed 2025-07-15, so kept through 2028-07-15).
 */

beforeEach(function (): void {
    $this->april = ReportFiling::factory()->create([
        'report_type' => ReportType::AprilQuarterly,
        'close_of_books' => '2025-03-31',
        'filed_on' => '2025-04-15',
    ]);
    $this->july = ReportFiling::factory()->create([
        'report_type' => ReportType::JulyQuarterly,
        'close_of_books' => '2025-06-30',
        'filed_on' => '2025-07-15',
    ]);
});

test('an owner erases an erasable contributor, with every contribution, follow-up and answer, and only that contributor', function (): void {
    $erasable = Contributor::factory()->create([
        'name' => 'Imogen Threadneedle',
        'mailing_address' => '41 Elm Street, Cambridge, MA 02139',
    ]);
    $first = Contribution::factory()->for($erasable)->create(['received_on' => '2025-01-20']);
    $second = Contribution::factory()->for($erasable)->create(['received_on' => '2025-03-31']);
    $request = FollowUpRequest::factory()->for($second)->create([
        'method' => FollowUpMethod::Telephone,
        'memo' => 'Called Imogen Threadneedle; employer to follow by mail.',
    ]);
    // Two answers, so an erasure that reaches only the one that stands leaves
    // the other behind.
    $answer = ContributorAnswer::factory()->for($erasable)->create(['received_on' => '2025-04-20', 'occupation' => 'Quill mender', 'employer' => 'Zebulon Works']);
    $laterAnswer = ContributorAnswer::factory()->for($erasable)->create(['received_on' => '2025-05-02', 'occupation' => 'Quill mender', 'employer' => null]);

    // Still kept on the same day: covered by the July report.
    $kept = Contributor::factory()->create([
        'name' => 'Bartholomew Quill',
        'mailing_address' => '9 Birch Lane, Albany, NY 12207',
    ]);
    $keptContribution = Contribution::factory()->for($kept)->create(['received_on' => '2025-04-01']);
    $keptRequest = FollowUpRequest::factory()->for($keptContribution)->create([
        'method' => FollowUpMethod::Mail,
        'memo' => 'Wrote to Bartholomew Quill for his occupation.',
    ]);
    $keptAnswer = ContributorAnswer::factory()->for($kept)->create(['received_on' => '2025-05-02', 'occupation' => 'Cooper', 'employer' => 'Albany Barrels']);

    // Present before, so an absence after is the erasure and not a search
    // that could find nothing.
    expect(campaignColumnsHolding('Imogen Threadneedle'))->toBe(['contributors.name', 'follow_up_requests.memo'])
        ->and(campaignColumnsHolding('41 Elm Street'))->toBe(['contributors.mailing_address'])
        ->and(campaignColumnsHolding('Quill mender'))->toBe(['contributor_answers.occupation'])
        ->and(campaignColumnsHolding('Zebulon Works'))->toBe(['contributor_answers.employer'])
        ->and(campaignColumnsHolding('Bartholomew Quill'))->toBe(['contributors.name', 'follow_up_requests.memo']);

    // Each corrected twice, on the days they were given, so an erasure that
    // reaches only one correction, or everybody's, is seen.
    foreach ([$second, $keptContribution] as $contribution) {
        $contribution->correct(4100, $contribution->received_on->format('Y-m-d'));
        $contribution->correct(4200, $contribution->received_on->format('Y-m-d'));
    }
    expect(ContributionCorrection::query()->count())->toBe(4)
        // A correction is no home of the person.
        ->and(campaignColumnsHolding('Imogen Threadneedle'))->toBe(['contributors.name', 'follow_up_requests.memo']);

    $this->travelTo('2028-04-16 12:00:00');

    $this->actingAs(User::factory()->owner()->create())
        ->delete($this->campaignUrl('contributors/'.$erasable->getKey()))
        ->assertRedirect(route('contributions.index'));

    expect(campaignColumnsHolding('Imogen Threadneedle'))->toBe([])
        ->and(campaignColumnsHolding('41 Elm Street'))->toBe([])
        ->and(campaignColumnsHolding('Quill mender'))->toBe([])
        ->and(campaignColumnsHolding('Zebulon Works'))->toBe([])
        ->and(campaignColumnsHolding('Bartholomew Quill'))->toBe(['contributors.name', 'follow_up_requests.memo']);
    $this->assertModelMissing($erasable);
    $this->assertModelMissing($first);
    $this->assertModelMissing($second);
    $this->assertModelMissing($request);
    $this->assertModelMissing($answer);
    $this->assertModelMissing($laterAnswer);
    expect(ContributionCorrection::query()->pluck('contribution_id')->all())->toBe([$keptContribution->getKey(), $keptContribution->getKey()]);
    $this->assertModelExists($kept);
    $this->assertModelExists($keptContribution);
    $this->assertModelExists($keptRequest);
    $this->assertModelExists($keptAnswer);
    $this->assertModelExists($this->april);
    $this->assertModelExists($this->july);
});

test('a contributor is kept through the latest report any of their contributions relates to, and erasable the day after', function (): void {
    // One contribution in each period, so a rule read from only the first
    // contribution would let the erasure through a quarter early.
    $contributor = Contributor::factory()->create();
    $april = Contribution::factory()->for($contributor)->create(['received_on' => '2025-02-10']);
    $july = Contribution::factory()->for($contributor)->create(['received_on' => '2025-05-01']);
    $owner = User::factory()->owner()->create();

    $this->travelTo('2028-07-15 23:59:00');

    $this->actingAs($owner)
        ->from($this->campaignUrl('contributions'))
        ->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertRedirect($this->campaignUrl('contributions'))
        ->assertInvalid(['contributor' => 'These records are kept through 2028-07-15.']);

    $this->assertModelExists($contributor);
    $this->assertModelExists($april);
    $this->assertModelExists($july);

    $this->travelTo('2028-07-16 00:01:00');

    $this->actingAs($owner)
        ->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertRedirect(route('contributions.index'));

    $this->assertModelMissing($contributor);
    $this->assertModelMissing($april);
    $this->assertModelMissing($july);
});

test('a contributor with a contribution no recorded report covers is kept, however late', function (): void {
    $contributor = Contributor::factory()->create();
    $covered = Contribution::factory()->for($contributor)->create(['received_on' => '2025-02-10']);
    $uncovered = Contribution::factory()->for($contributor)->create(['received_on' => '2025-07-01']);

    $this->travelTo('2040-01-01 12:00:00');

    $this->actingAs(User::factory()->owner()->create())
        ->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertInvalid(['contributor' => 'A contribution from this contributor is not yet covered by a recorded report.']);

    $this->assertModelExists($contributor);
    $this->assertModelExists($covered);
    $this->assertModelExists($uncovered);
});

test('the contributions list shows each contributor\'s retention, and the filing that sets it', function (): void {
    $erasable = Contributor::factory()->create(['name' => 'Ada Erasable']);
    Contribution::factory()->for($erasable)->create(['received_on' => '2025-02-10']);
    $kept = Contributor::factory()->create(['name' => 'Ben Kept']);
    Contribution::factory()->for($kept)->create(['received_on' => '2025-05-01']);
    $uncovered = Contributor::factory()->create(['name' => 'Cy Uncovered']);
    Contribution::factory()->for($uncovered)->create(['received_on' => '2025-08-01']);

    $this->travelTo('2028-04-16 12:00:00');

    $retention = fn (array $contributions, string $name): array => collect($contributions)
        ->firstWhere('contributor.name', $name)['contributor']['retention'];

    $props = $this->actingAs(User::factory()->owner()->create())
        ->get($this->campaignUrl('contributions'))
        ->assertOk()
        ->inertiaProps();

    expect($retention($props['contributions'], 'Ada Erasable'))->toBe([
        'kept_through' => '2028-04-15',
        'kept_by' => ['report_type' => 'april_quarterly', 'close_of_books' => '2025-03-31', 'filed_on' => '2025-04-15'],
        'amended_on' => null,
        'erasable' => true,
        'earlier_date' => null,
        'earlier_filing' => null,
        'amendment_unread' => false,
        'amended_since' => [],
    ])->and($retention($props['contributions'], 'Ben Kept'))->toBe([
        'kept_through' => '2028-07-15',
        'kept_by' => ['report_type' => 'july_quarterly', 'close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15'],
        'amended_on' => null,
        'erasable' => false,
        'earlier_date' => null,
        'earlier_filing' => null,
        'amendment_unread' => false,
        'amended_since' => [],
    ])->and($retention($props['contributions'], 'Cy Uncovered'))->toBe([
        'kept_through' => null,
        'kept_by' => null,
        'amended_on' => null,
        'erasable' => false,
        'earlier_date' => null,
        'earlier_filing' => null,
        'amendment_unread' => false,
        'amended_since' => [],
    ]);
});

test('records are kept for the longest that any date a contribution ever had requires (D-142)', function (string $typed, string $right, ?array $earlier): void {
    // Kept through 2028-07-15 either way: by the date first typed, or by the
    // right one. Read from the corrected date alone, the first would be
    // erasable three months sooner.
    $contributor = Contributor::factory()->create();
    $contribution = Contribution::factory()->for($contributor)->create(['received_on' => $typed]);
    $this->travelTo('2025-08-01 12:00:00');
    $contribution->correct($contribution->amount_cents, $right);
    $owner = User::factory()->owner()->create();
    $erase = fn () => $this->actingAs($owner)->delete($this->campaignUrl('contributors/'.$contributor->getKey()));

    $this->travelTo('2028-07-15 23:59:00');
    $retention = $this->actingAs($owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions.0.contributor.retention');

    expect($retention)->toBe([
        'kept_through' => '2028-07-15',
        'kept_by' => ['report_type' => 'july_quarterly', 'close_of_books' => '2025-06-30', 'filed_on' => '2025-07-15'],
        'amended_on' => null,
        'erasable' => false,
        'earlier_date' => $earlier,
        'earlier_filing' => null,
        'amendment_unread' => true,
        'amended_since' => [],
    ]);
    $erase()->assertInvalid(['contributor' => 'These records are kept through 2028-07-15.']);
    $this->assertModelExists($contributor);

    $this->travelTo('2028-07-16 00:01:00');
    $erase()->assertRedirect(route('contributions.index'))->assertSessionHasNoErrors();
    $this->assertModelMissing($contributor);
})->with([
    'typed in July\'s period, right in April\'s' => ['2025-04-01', '2025-03-31', ['received_on' => '2025-04-01', 'covered' => true]],
    'typed in April\'s, right in July\'s' => ['2025-03-31', '2025-04-01', null],
]);

test('an earlier date no recorded report covers keeps the records, and the owner is told which', function (): void {
    $contributor = Contributor::factory()->create();
    $contribution = Contribution::factory()->for($contributor)->create(['received_on' => '2025-07-01']);
    $this->travelTo('2025-08-01 12:00:00');
    $contribution->correct($contribution->amount_cents, '2025-02-10');
    $owner = User::factory()->owner()->create();

    // A day past what the page would otherwise say the records are kept through.
    $this->travelTo('2028-04-16 12:00:00');

    expect($this->actingAs($owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions.0.contributor.retention'))
        ->toMatchArray(['kept_through' => '2028-04-15', 'erasable' => false, 'earlier_date' => ['received_on' => '2025-07-01', 'covered' => false]]);

    $this->actingAs($owner)->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertInvalid(['contributor' => 'An earlier date of receipt, 2025-07-01, is not yet covered by a recorded report.']);
    $this->assertModelExists($contributor);
});

test('a date that was neither the first typed nor the one that stands keeps the records too (D-142)', function (): void {
    // Typed in April's period and right in it, with July's in between: asked
    // of the first and the last alone, erasable three months sooner.
    $contributor = Contributor::factory()->create();
    $contribution = Contribution::factory()->for($contributor)->create(['received_on' => '2025-03-31']);
    $owner = User::factory()->owner()->create();
    $this->travelTo('2025-08-01 12:00:00');
    $contribution->correct($contribution->amount_cents, '2025-04-01');
    $contribution->correct($contribution->amount_cents, '2025-02-10');

    $this->travelTo('2028-07-15 23:59:00');

    expect($this->actingAs($owner)->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions.0.contributor.retention'))
        ->toMatchArray(['kept_through' => '2028-07-15', 'erasable' => false, 'earlier_date' => ['received_on' => '2025-04-01', 'covered' => true]]);

    $this->actingAs($owner)->delete($this->campaignUrl('contributors/'.$contributor->getKey()))
        ->assertInvalid(['contributor' => 'These records are kept through 2028-07-15.']);
    $this->assertModelExists($contributor);
});

test('a correction no filed report covers says nothing about amending one', function (): void {
    $contribution = Contribution::factory()->create(['received_on' => '2025-07-02']);
    $this->travelTo('2025-08-01 12:00:00');
    $contribution->correct($contribution->amount_cents + 100, '2025-07-02');

    expect($this->actingAs(User::factory()->owner()->create())->get($this->campaignUrl('contributions'))->assertOk()->inertiaProps('contributions.0.contributor.retention'))
        ->toMatchArray(['earlier_date' => null, 'amendment_unread' => false]);
});

test('a refused erasure puts nothing of the contributor in the application log (deferral 34)', function (): void {
    $name = 'needle-'.Str::random(12);
    $street = 'street-'.Str::random(12);
    $contributor = Contributor::factory()->create(['name' => $name, 'mailing_address' => $street]);
    Contribution::factory()->for($contributor)->create(['received_on' => '2025-02-10']);
    $this->travelTo('2028-04-15 12:00:00');

    $log = (string) config('logging.channels.single.path');
    clearstatcache(true, $log);
    $before = is_file($log) ? filesize($log) : 0;

    $response = $this->actingAs(User::factory()->owner()->create())
        ->delete($this->campaignUrl('contributors/'.$contributor->getKey()));

    $canary = 'canary-'.Str::random(12);
    Log::info($canary);

    clearstatcache(true, $log);
    $appended = (string) file_get_contents($log, offset: $before);

    expect($appended)->toContain($canary)
        ->and($appended)->not->toContain($name)
        ->and($appended)->not->toContain($street);
    $this->assertModelExists($contributor);

    $response->assertInvalid(['contributor']);
});
