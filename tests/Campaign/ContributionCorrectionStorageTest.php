<?php

declare(strict_types=1);

use App\Models\Contribution;
use App\Models\ContributionCorrection;
use Illuminate\Support\Facades\Schema;

/*
 * What the sixth donations slice stores when an owner puts right a
 * contribution's amount or date of receipt (D-140), and what refuses a change
 * made any other way.
 *
 * The contribution's own columns hold the right values and each correction
 * holds the two it replaced, so the first typed value survives only if every
 * change goes through Contribution::correct().
 */

test('a correction holds its contribution and the two values it replaced, and nothing else', function (): void {
    // Exhaustive: no owner (D-145), and no free text, which would be a new
    // home of a person.
    expect(Schema::getColumnListing('contribution_corrections'))->toBe([
        'id',
        'contribution_id',
        'amount_cents',
        'received_on',
        'created_at',
        'updated_at',
    ]);
});

test('a corrected contribution cannot be deleted from under its corrections', function (): void {
    $correction = ContributionCorrection::factory()->create();

    $refusal = refusalFrom(fn () => $correction->contribution->delete());

    // 23001, restrict_violation, as for a contribution holding requests.
    expect($refusal?->getCode())->toBe('23001');
    $this->assertModelExists($correction);
});

test('a contribution\'s amount or date changed around the one writer is refused, and nothing changes', function (array $change): void {
    $contribution = Contribution::factory()->create(['amount_cents' => 2500, 'received_on' => '2026-06-01']);

    expect(fn () => $contribution->update($change))->toThrow(LogicException::class, 'Contribution::correct()');

    expect($contribution->fresh()?->typed())->toBe(['amount_cents' => 2500, 'received_on' => '2026-06-01'])
        ->and(ContributionCorrection::query()->count())->toBe(0);

    // The same change through the writer goes through, so the refusal above
    // was the path's and not the value's.
    expect($contribution->refresh()->correct($change['amount_cents'] ?? 2500, $change['received_on'] ?? '2026-06-01'))->toBeTrue()
        ->and(ContributionCorrection::query()->count())->toBe(1);

    // And a correction does not leave the door open behind it.
    expect(fn () => $contribution->update(['amount_cents' => 1]))->toThrow(LogicException::class);
})->with([
    'the amount' => [['amount_cents' => 25000]],
    'the date' => [['received_on' => '2026-05-01']],
]);
