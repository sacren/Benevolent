<?php

declare(strict_types=1);

use App\Donations\HouseElectionCycle;

/*
 * Which House election cycle a contribution belongs to, by its date of receipt.
 *
 * The cycles are the FEC's own table, read at Phase 11 Step 2 from
 * https://www.fec.gov/help-candidates-and-committees/filing-reports/election-cycle-aggregation/
 * on 2026-12-01: "An election cycle begins the day after the previous general
 * election for a given federal office and ends on the date of the general
 * election for that office." Nothing here is legal advice.
 *
 * Both ends of both shipped cycles are asked, and a date on each side of the
 * shipped range, because a boundary proven from one side is not proven (Blueprint
 * §3, the sixth blind spot).
 */

test('a date of receipt falls in the cycle whose dates include it, at both ends', function (string $receivedOn, int $year): void {
    expect(HouseElectionCycle::containing($receivedOn)?->year)->toBe($year);
})->with([
    'the 2026 cycle\'s first day, the day after the 2024 general' => ['2024-11-06', 2026],
    'the 2026 general itself, the 2026 cycle\'s last day' => ['2026-11-03', 2026],
    'the day after the 2026 general, the 2028 cycle\'s first day' => ['2026-11-04', 2028],
    'the 2028 general itself, the 2028 cycle\'s last day' => ['2028-11-07', 2028],
]);

test('a date outside every shipped cycle belongs to none', function (string $receivedOn): void {
    expect(HouseElectionCycle::containing($receivedOn))->toBeNull();
})->with([
    'the 2024 general, the last day of a cycle not shipped' => ['2024-11-05'],
    'the day after the 2028 general' => ['2028-11-08'],
]);

test('the 2026 cycle carries the FEC table\'s dates', function (): void {
    $cycle = HouseElectionCycle::containing('2025-06-01');

    expect($cycle)->toEqual(new HouseElectionCycle(2026, '2024-11-06', '2026-11-03'));
});
