<?php

declare(strict_types=1);

namespace App\Donations;

/**
 * A House election cycle, as the FEC dates it.
 *
 * Read at Phase 11 Step 2 (2026-12-01) from
 * https://www.fec.gov/help-candidates-and-committees/filing-reports/election-cycle-aggregation/:
 * "An election cycle begins the day after the previous general election for a
 * given federal office and ends on the date of the general election for that
 * office." The cycles are that page's table, shipped as data rather than worked
 * out from a calendar formula nobody here has read (D-101), so a new row is
 * added every two years and a date outside every row belongs to no cycle.
 *
 * **Not covered, deliberately:** special elections, whose dates the page says
 * "will vary", and a contribution designated for another cycle, which 11 CFR
 * 100.3(b) moves into that cycle and this slice does not record. Nothing here
 * is legal advice.
 */
final readonly class HouseElectionCycle
{
    /**
     * The FEC table's House rows: the cycle's year, its first day and its last.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private const array CYCLES = [
        2026 => ['2024-11-06', '2026-11-03'],
        2028 => ['2026-11-04', '2028-11-07'],
    ];

    public function __construct(
        public int $year,
        public string $startsOn,
        public string $endsOn,
    ) {}

    /**
     * The cycle a contribution received on this date (`Y-m-d`) belongs to, or
     * null when no shipped cycle includes it.
     */
    public static function containing(string $receivedOn): ?self
    {
        foreach (self::CYCLES as $year => [$startsOn, $endsOn]) {
            if ($receivedOn >= $startsOn && $receivedOn <= $endsOn) {
                return new self($year, $startsOn, $endsOn);
            }
        }

        return null;
    }
}
