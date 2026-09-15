<?php

declare(strict_types=1);

use App\Donations\Itemization;

/*
 * The one rule the first donations slice computes (D-101): a contribution from
 * an individual is itemized when it "Exceeds $200 or" "Aggregates over $200 when
 * added to other contributions received from the same source during the
 * election cycle" (https://www.fec.gov/help-candidates-and-committees/filing-reports/individual-contributions/,
 * read 2026-12-01). The aggregate is the election-cycle-to-date total from that
 * source including the contribution itself.
 *
 * The rule discriminates on three things, and every one has a fixture on each
 * side: over $200 against exactly $200, one source against two, and this cycle
 * against the next. "The same source" is the contributor row an owner picked
 * (D-101). Whether an earlier contribution below the threshold is itemized once
 * a later one carries the aggregate over is read and not settled (Step 2's free
 * check 1); this encodes the fec.gov page's wording, which names the contribution
 * that carries it over. Nothing here is legal advice.
 */

/**
 * @return array{id: int, contributor_id: int, amount_cents: int, received_on: string}
 */
function receivedContribution(int $id, int $contributorId, int $amountCents, string $receivedOn): array
{
    return ['id' => $id, 'contributor_id' => $contributorId, 'amount_cents' => $amountCents, 'received_on' => $receivedOn];
}

test('a single contribution is itemized only when it exceeds $200', function (int $amountCents, bool $itemized): void {
    $result = Itemization::of([receivedContribution(1, 1, $amountCents, '2026-03-01')]);

    expect($result[1])->toBe(['cycle' => 2026, 'aggregate_cents' => $amountCents, 'itemized' => $itemized]);
})->with([
    'exactly $200 is not over' => [20000, false],
    'one cent over $200' => [20001, true],
]);

test('the FEC\'s own example: $75 then $185 from one source in one cycle itemizes the $185 at $260', function (): void {
    $result = Itemization::of([
        receivedContribution(1, 1, 7500, '2026-01-15'),
        receivedContribution(2, 1, 18500, '2026-03-01'),
    ]);

    expect($result)->toBe([
        1 => ['cycle' => 2026, 'aggregate_cents' => 7500, 'itemized' => false],
        2 => ['cycle' => 2026, 'aggregate_cents' => 26000, 'itemized' => true],
    ]);
});

test('the same amounts from two sources are aggregated apart, and neither is itemized', function (): void {
    $result = Itemization::of([
        receivedContribution(1, 1, 7500, '2026-01-15'),
        receivedContribution(2, 2, 18500, '2026-03-01'),
    ]);

    expect($result)->toBe([
        1 => ['cycle' => 2026, 'aggregate_cents' => 7500, 'itemized' => false],
        2 => ['cycle' => 2026, 'aggregate_cents' => 18500, 'itemized' => false],
    ]);
});

test('the same amounts from one source across two cycles are aggregated apart, and neither is itemized', function (): void {
    $result = Itemization::of([
        receivedContribution(1, 1, 7500, '2026-11-03'),
        receivedContribution(2, 1, 18500, '2026-11-04'),
    ]);

    expect($result)->toBe([
        1 => ['cycle' => 2026, 'aggregate_cents' => 7500, 'itemized' => false],
        2 => ['cycle' => 2028, 'aggregate_cents' => 18500, 'itemized' => false],
    ]);
});

test('once a source is over $200 in a cycle, each later contribution is itemized whatever its amount', function (): void {
    $result = Itemization::of([
        receivedContribution(1, 1, 15000, '2026-01-15'),
        receivedContribution(2, 1, 6000, '2026-02-15'),
        receivedContribution(3, 1, 100, '2026-03-15'),
    ]);

    expect($result)->toBe([
        1 => ['cycle' => 2026, 'aggregate_cents' => 15000, 'itemized' => false],
        2 => ['cycle' => 2026, 'aggregate_cents' => 21000, 'itemized' => true],
        3 => ['cycle' => 2026, 'aggregate_cents' => 21100, 'itemized' => true],
    ]);
});

test('the aggregate runs in order of receipt, not in the order the list was given', function (): void {
    $result = Itemization::of([
        receivedContribution(1, 1, 18500, '2026-03-01'),
        receivedContribution(2, 1, 7500, '2026-01-15'),
    ]);

    expect($result[2])->toBe(['cycle' => 2026, 'aggregate_cents' => 7500, 'itemized' => false])
        ->and($result[1])->toBe(['cycle' => 2026, 'aggregate_cents' => 26000, 'itemized' => true]);
});

test('two contributions received on the same day run in the order they were recorded', function (): void {
    $result = Itemization::of([
        receivedContribution(2, 1, 18500, '2026-03-01'),
        receivedContribution(1, 1, 7500, '2026-03-01'),
    ]);

    expect($result[1]['aggregate_cents'])->toBe(7500)
        ->and($result[2]['aggregate_cents'])->toBe(26000);
});

test('a contribution received outside every shipped cycle is refused rather than aggregated', function (): void {
    expect(fn () => Itemization::of([receivedContribution(1, 1, 5000, '2028-11-08')]))
        ->toThrow(InvalidArgumentException::class, '2028-11-08');
});
