<?php

declare(strict_types=1);

use App\Models\Contributor;
use App\Models\ContributorAnswer;
use Illuminate\Support\Facades\Schema;

/*
 * What the fifth donations slice stores of a donor's answer to a follow-up
 * (D-123, D-124), and what the database refuses.
 *
 * An answer belongs to the contributor, because the person supplies the
 * information and not the contribution. It names what a donor does and for
 * whom, so it is a new home of a person: the erasure search must reach both
 * columns, and a contributor holding answers cannot be deleted from under
 * them.
 */

test('an answer holds its contributor, the day it arrived, whether they declined, and the two disclosures, and nothing else', function (): void {
    // Exhaustive, as for contributors: D-126 lets an answer supply these two
    // and no other, and a column added later without thinking is the one that
    // would let it.
    expect(Schema::getColumnListing('contributor_answers'))->toBe([
        'id',
        'contributor_id',
        'received_on',
        'declined',
        'occupation',
        'employer',
        'created_at',
        'updated_at',
    ]);
});

test('a contributor holding answers cannot be deleted from under them', function (): void {
    $contributor = Contributor::factory()->create();
    $answer = ContributorAnswer::factory()->for($contributor)->create();

    $refusal = refusalFrom(fn () => $contributor->delete());

    // 23001, restrict_violation, as for a contribution holding requests.
    expect($refusal?->getCode())->toBe('23001');
    $this->assertModelExists($contributor);
    $this->assertModelExists($answer);
});

test('an answer keeps its date as a date and the refusal as a boolean', function (): void {
    $answer = ContributorAnswer::factory()->declined()->create(['received_on' => '2026-03-10']);

    $fresh = $answer->fresh();

    expect($fresh->received_on->toDateString())->toBe('2026-03-10')
        ->and($fresh->declined)->toBeTrue()
        ->and($fresh->occupation)->toBeNull()
        ->and($fresh->employer)->toBeNull()
        ->and($fresh->contributor->is($answer->contributor))->toBeTrue();
});

test('the erasure search reaches both disclosures', function (): void {
    // campaignColumnsHolding() finds only the needle a test plants.
    ContributorAnswer::factory()->create(['occupation' => 'needle-in-occupation', 'employer' => 'needle-in-employer']);

    expect(campaignColumnsHolding('needle-in-occupation'))->toBe(['contributor_answers.occupation'])
        ->and(campaignColumnsHolding('needle-in-employer'))->toBe(['contributor_answers.employer']);
});
