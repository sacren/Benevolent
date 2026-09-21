<?php

declare(strict_types=1);

use App\Donations\CalendarYearRecordkeeping;

/*
 * The rule the second donations slice computes (D-111): a contribution's
 * records must identify it by occupation and employer when it "exceeds $200,
 * either by itself or when added to the contributor's previous contributions
 * made during the same calendar year", and "If a person has already
 * contributed an aggregate amount of over $200 during a calendar year, each
 * subsequent contribution, regardless of amount, must be identified in the
 * same way" (https://www.fec.gov/help-candidates-and-committees/keeping-records/recording-receipts/,
 * read 2026-12-13). The aggregate is the calendar-year-to-date total from that
 * source including the contribution itself.
 *
 * The rule discriminates on four things, and every one has a fixture on each
 * side: over $200 against exactly $200, one source against two, this calendar
 * year against the next (where the House cycle does not change), and one House
 * cycle against the next (where the calendar year does not change). The flag
 * discriminates on whether identification is required and on whether either
 * answer is missing. "The same source" is the contributor row an owner picked
 * (D-101). Nothing here is legal advice.
 */

/**
 * @return array{id: int, contributor_id: int, amount_cents: int, received_on: string, employer: string|null, occupation: string|null}
 */
function recordedContribution(int $id, int $contributorId, int $amountCents, string $receivedOn, ?string $employer = 'Riverside Hospital', ?string $occupation = 'Nurse'): array
{
    return [
        'id' => $id,
        'contributor_id' => $contributorId,
        'amount_cents' => $amountCents,
        'received_on' => $receivedOn,
        'employer' => $employer,
        'occupation' => $occupation,
    ];
}

test('a single contribution must be identified only when it exceeds $200', function (int $amountCents, bool $required): void {
    $result = CalendarYearRecordkeeping::of([recordedContribution(1, 1, $amountCents, '2026-03-01')]);

    expect($result[1])->toBe([
        'calendar_year_aggregate_cents' => $amountCents,
        'identification_required' => $required,
        'identification_incomplete' => false,
    ]);
})->with([
    'exactly $200 is not over' => [20000, false],
    'one cent over $200' => [20001, true],
]);

test('the contribution that carries the calendar-year total over $200 must be identified, and the one before it need not be', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(1, 1, 15000, '2026-01-15'),
        recordedContribution(2, 1, 6000, '2026-02-15'),
    ]);

    expect($result)->toBe([
        1 => ['calendar_year_aggregate_cents' => 15000, 'identification_required' => false, 'identification_incomplete' => false],
        2 => ['calendar_year_aggregate_cents' => 21000, 'identification_required' => true, 'identification_incomplete' => false],
    ]);
});

test('once a source is over $200 in a calendar year, each later contribution that year must be identified whatever its amount', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(1, 1, 20001, '2026-01-15'),
        recordedContribution(2, 1, 100, '2026-12-31'),
    ]);

    expect($result[2])->toBe(['calendar_year_aggregate_cents' => 20101, 'identification_required' => true, 'identification_incomplete' => false]);
});

test('the same amounts from two sources are added up apart, and neither must be identified', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(1, 1, 15000, '2026-01-15'),
        recordedContribution(2, 2, 6000, '2026-02-15'),
    ]);

    expect($result)->toBe([
        1 => ['calendar_year_aggregate_cents' => 15000, 'identification_required' => false, 'identification_incomplete' => false],
        2 => ['calendar_year_aggregate_cents' => 6000, 'identification_required' => false, 'identification_incomplete' => false],
    ]);
});

test('the total starts again on January 1 although the House cycle runs on', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(1, 1, 15000, '2025-12-31'),
        recordedContribution(2, 1, 6000, '2026-01-01'),
    ]);

    expect($result)->toBe([
        1 => ['calendar_year_aggregate_cents' => 15000, 'identification_required' => false, 'identification_incomplete' => false],
        2 => ['calendar_year_aggregate_cents' => 6000, 'identification_required' => false, 'identification_incomplete' => false],
    ]);
});

test('the total runs on across a House general election although the cycle starts again', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(1, 1, 15000, '2026-11-03'),
        recordedContribution(2, 1, 6000, '2026-11-04'),
    ]);

    expect($result[2])->toBe(['calendar_year_aggregate_cents' => 21000, 'identification_required' => true, 'identification_incomplete' => false]);
});

test('the total runs in order of receipt, not in the order the list was given', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(1, 1, 6000, '2026-02-15'),
        recordedContribution(2, 1, 15000, '2026-01-15'),
    ]);

    expect($result[2]['calendar_year_aggregate_cents'])->toBe(15000)
        ->and($result[1]['calendar_year_aggregate_cents'])->toBe(21000);
});

test('two contributions received on the same day run in the order they were recorded', function (): void {
    $result = CalendarYearRecordkeeping::of([
        recordedContribution(2, 1, 6000, '2026-03-01'),
        recordedContribution(1, 1, 15000, '2026-03-01'),
    ]);

    expect($result[1]['calendar_year_aggregate_cents'])->toBe(15000)
        ->and($result[2]['calendar_year_aggregate_cents'])->toBe(21000);
});

test('a contribution that must be identified is flagged when its contributor lacks an occupation or an employer', function (?string $employer, ?string $occupation, bool $incomplete): void {
    $result = CalendarYearRecordkeeping::of([recordedContribution(1, 1, 20001, '2026-03-01', $employer, $occupation)]);

    expect($result[1]['identification_incomplete'])->toBe($incomplete);
})->with([
    'both given' => ['Riverside Hospital', 'Nurse', false],
    'no employer' => [null, 'Nurse', true],
    'no occupation' => ['Riverside Hospital', null, true],
    'neither' => [null, null, true],
]);

test('a contribution that need not be identified is never flagged, whatever its contributor lacks', function (): void {
    $result = CalendarYearRecordkeeping::of([recordedContribution(1, 1, 20000, '2026-03-01', null, null)]);

    expect($result[1])->toBe(['calendar_year_aggregate_cents' => 20000, 'identification_required' => false, 'identification_incomplete' => false]);
});
