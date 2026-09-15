<?php

declare(strict_types=1);

namespace App\Donations;

use InvalidArgumentException;

/**
 * Whether a contribution from an individual is itemized, and the
 * election-cycle-to-date aggregate it is itemized with: the one rule the first
 * donations slice computes (D-101).
 *
 * Read at Phase 11 Step 2 (2026-12-01) from
 * https://www.fec.gov/help-candidates-and-committees/filing-reports/individual-contributions/:
 * a contribution is itemized when it "Exceeds $200 or" "Aggregates over $200
 * when added to other contributions received from the same source during the
 * election cycle." Once a source is over, each later contribution in the cycle
 * is itemized whatever its amount ("each additional contribution from the
 * individual shall be separately itemized", 11 CFR 104.8(b)).
 *
 * **"The same source" is the contributor row an owner picked**, so two rows for
 * one person are aggregated apart (D-101's accepted cost). **Read and not
 * settled:** whether an earlier contribution below the threshold is itemized
 * once a later one carries the aggregate over; this encodes the fec.gov page's
 * wording, which names the contribution that carries it over. Nothing here is
 * legal advice.
 */
final class Itemization
{
    /**
     * "$200", in cents; a contribution must exceed it, not reach it.
     */
    public const int THRESHOLD_CENTS = 20000;

    /**
     * Each contribution's cycle, aggregate and verdict, keyed by its id.
     *
     * The aggregate runs in order of receipt, and in order of recording (the id)
     * between contributions received on the same day.
     *
     * @param  list<array{id: int, contributor_id: int, amount_cents: int, received_on: string}>  $contributions
     * @return array<int, array{cycle: int, aggregate_cents: int, itemized: bool}>
     *
     * @throws InvalidArgumentException when a contribution was received outside every shipped cycle
     */
    public static function of(array $contributions): array
    {
        usort($contributions, fn (array $a, array $b): int => [$a['received_on'], $a['id']] <=> [$b['received_on'], $b['id']]);

        $running = [];
        $result = [];

        foreach ($contributions as $contribution) {
            $cycle = HouseElectionCycle::containing($contribution['received_on'])
                ?? throw new InvalidArgumentException("No shipped House election cycle includes {$contribution['received_on']}.");

            $source = $contribution['contributor_id'].'@'.$cycle->year;
            $running[$source] = ($running[$source] ?? 0) + $contribution['amount_cents'];

            $result[$contribution['id']] = [
                'cycle' => $cycle->year,
                'aggregate_cents' => $running[$source],
                'itemized' => $running[$source] > self::THRESHOLD_CENTS,
            ];
        }

        ksort($result);

        return $result;
    }
}
