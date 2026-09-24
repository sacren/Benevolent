<?php

declare(strict_types=1);

use App\Donations\FollowUpMethod;
use App\Models\Contribution;
use App\Models\FollowUpRequest;
use Illuminate\Support\Facades\Schema;

/*
 * What the third donations slice stores of a best-efforts follow-up request
 * (D-113), and what the database refuses.
 *
 * A request belongs to the contribution it asks about, because the page counts
 * "30 days of receipt of the contribution" per contribution, and a contribution
 * may have several ("at least one"). Its memorandum is free text about a real
 * person, so it is a new home of one: the erasure search must reach it, and a
 * contribution holding requests cannot be deleted from under them, because
 * "Committees must retain records of follow-up requests" (fec.gov,
 * best-efforts-document-receipts, read 2026-12-15). Nothing here is legal advice.
 */

test('a follow-up request holds its contribution, its date, its method, the envelope and the memorandum, and nothing else', function (): void {
    // Exhaustive, as for contributors: a column added later without thinking
    // is the one that would put a second kind of person here, an email above
    // all, which D-113 left out with the mail.
    expect(Schema::getColumnListing('follow_up_requests'))->toBe([
        'id',
        'contribution_id',
        'requested_on',
        'method',
        'envelope_enclosed',
        'memo',
        'created_at',
        'updated_at',
    ]);
});

test('a contribution holding follow-up requests cannot be deleted, so the record a committee keeps cannot go with it', function (): void {
    $contribution = Contribution::factory()->create();
    $request = FollowUpRequest::factory()->for($contribution)->create();

    $refusal = refusalFrom(fn () => $contribution->delete());

    // 23001, restrict_violation, as for a contributor with contributions; the
    // default NO ACTION raises 23503 and a cascade raises nothing.
    expect($refusal?->getCode())->toBe('23001');
    $this->assertModelExists($contribution);
    $this->assertModelExists($request);
});

test('a contribution with no follow-up requests can still be deleted by the database', function (): void {
    $contribution = Contribution::factory()->create();

    $contribution->delete();

    $this->assertModelMissing($contribution);
});

test('a follow-up request keeps its date as a date, its method as the enum and the envelope as a boolean or null', function (): void {
    $request = FollowUpRequest::factory()->create([
        'requested_on' => '2026-03-10',
        'method' => FollowUpMethod::Mail,
        'envelope_enclosed' => false,
    ]);

    $fresh = $request->fresh();

    expect($fresh->requested_on->toDateString())->toBe('2026-03-10')
        ->and($fresh->method)->toBe(FollowUpMethod::Mail)
        ->and($fresh->envelope_enclosed)->toBeFalse()
        ->and($fresh->contribution->is($request->contribution))->toBeTrue();
});

test('the erasure search reaches the memorandum', function (): void {
    // campaignColumnsHolding() finds only the needle a test plants, so a column
    // nobody plants a needle in is a column the erasure guards cannot see.
    FollowUpRequest::factory()->create(['memo' => 'needle-in-memo']);

    expect(campaignColumnsHolding('needle-in-memo'))->toBe(['follow_up_requests.memo']);
});
