<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\Contributor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What the first donations slice stores of a contribution and its source
 * (D-101), and what the database refuses (D-103).
 *
 * A contributor is a table of its own, with no link to `supporters`: "the same
 * source" for the itemization aggregate is the contributor row an owner picked.
 * It holds the disclosures fec.gov lists for an itemized contribution from an
 * individual -- name, mailing address, employer, occupation -- and the first
 * two are required, because a committee keeps "Name and address of source" for
 * contributions "of any amount" (fec.gov, Recording receipts, read 2026-12-01).
 * Employer and occupation may be missing, because best efforts makes a missing
 * answer lawful. Nothing here is legal advice.
 *
 * The matching claim -- that the central database carries neither table --
 * lives in tests/Feature/CentralSchemaTest.php, for the reason L-18 records.
 */

test('a contributor holds exactly the source\'s disclosures, and nothing that ties it to a supporter', function (): void {
    // Exhaustive rather than a handful of `toContain`, because the column added
    // later without thinking is the one that would put a second kind of person
    // here -- an email, a supporter key -- and D-101 chose this table to hold
    // neither.
    expect(Schema::getColumnListing('contributors'))->toBe([
        'id',
        'name',
        'mailing_address',
        'employer',
        'occupation',
        'created_at',
        'updated_at',
    ]);
});

test('a contribution holds its source, its amount in cents and its date of receipt, and nothing about the person', function (): void {
    expect(Schema::getColumnListing('contributions'))->toBe([
        'id',
        'contributor_id',
        'amount_cents',
        'received_on',
        'created_at',
        'updated_at',
    ]);
});

test('a contributor without a name or a mailing address is refused by the database', function (string $missing): void {
    $refusal = refusalFrom(fn () => Contributor::factory()->create([$missing => null]));

    expect($refusal?->getCode())->toBe('23502');
})->with(['name', 'mailing_address']);

test('a contributor without an employer or an occupation is kept, because best efforts may leave them unknown', function (): void {
    $contributor = Contributor::factory()->create(['employer' => null, 'occupation' => null]);

    $this->assertModelExists($contributor);
});

test('a contributor with contributions cannot be deleted, so the record a committee keeps cannot go with them', function (): void {
    // D-103. The other half of the pair is below: a refusal for every delete
    // would satisfy this line exactly as the constraint does.
    $contributor = Contributor::factory()->create();
    $contribution = Contribution::factory()->for($contributor)->create();

    $refusal = refusalFrom(fn () => $contributor->delete());

    // 23001, restrict_violation: what PostgreSQL raises for ON DELETE RESTRICT
    // (measured; the default NO ACTION raises 23503 instead).
    expect($refusal?->getCode())->toBe('23001');
    $this->assertModelExists($contributor);
    $this->assertModelExists($contribution);
});

test('a contributor with no contributions can be deleted', function (): void {
    $contributor = Contributor::factory()->create();

    $contributor->delete();

    $this->assertModelMissing($contributor);
});

test('a contribution keeps its amount in whole cents and its date of receipt as a date', function (): void {
    $contribution = Contribution::factory()->create(['amount_cents' => 20001, 'received_on' => '2026-03-01']);

    $fresh = $contribution->fresh();

    expect($fresh->amount_cents)->toBe(20001)
        ->and($fresh->received_on->toDateString())->toBe('2026-03-01')
        ->and($fresh->contributor->is($contribution->contributor))->toBeTrue();
});

test('the erasure search reaches every contributor column that can hold a person', function (string $column): void {
    // campaignColumnsHolding() finds only the needle a test plants, so a column
    // nobody plants a needle in is a column the erasure guards cannot see (§3).
    // One distinct needle per column, so each answer names exactly one column.
    $needle = 'needle-in-'.$column;
    Contributor::factory()->create([$column => $needle]);

    expect(campaignColumnsHolding($needle))->toBe(['contributors.'.$column]);
})->with(['name', 'mailing_address', 'employer', 'occupation']);

test('a contributor\'s contributions are listed through it', function (): void {
    $contributor = Contributor::factory()->create();
    $other = Contributor::factory()->create();
    $mine = Contribution::factory()->for($contributor)->count(2)->create();
    Contribution::factory()->for($other)->create();

    expect($contributor->contributions->modelKeys())->toEqualCanonicalizing($mine->modelKeys())
        ->and(DB::table('contributions')->count())->toBe(3);
});
