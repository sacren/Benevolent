<?php

declare(strict_types=1);

namespace App\Donations;

/**
 * Whether a contribution's records must identify it by occupation and employer,
 * the calendar-year-to-date aggregate that decides it, and whether the
 * campaign still lacks either: the rule the second donations slice computes
 * (D-111).
 *
 * Read at Phase 12 Step 2 (2026-12-13) from
 * https://www.fec.gov/help-candidates-and-committees/keeping-records/recording-receipts/:
 * "For each contribution that exceeds $200, either by itself or when added to
 * the contributor's previous contributions made during the same calendar year,
 * records must identify that contribution by: Amount; Date of receipt; and
 * Contributor's full name and mailing address, occupation and employer." and
 * "If a person has already contributed an aggregate amount of over $200 during
 * a calendar year, each subsequent contribution, regardless of amount, must be
 * identified in the same way." (11 CFR 102.9(a)(2)).
 *
 * **The window is the calendar year, not the House cycle** App\Donations\Itemization
 * aggregates in, so the two totals part at January 1 (one cycle, two years)
 * and at a general election (two cycles, one year). **The flag is raised only
 * when identification is required:** amount, date, name and mailing address
 * are always held, so only occupation and employer can be missing, and below
 * the threshold their absence breaks no rule. **It reads the disclosures as
 * they stand now**, so a donor's answer closes the gap from the day it is
 * recorded (D-123), and a refusal, which is recorded apart, leaves it open
 * (D-124). **It does not decide whether a
 * best-efforts follow-up is owed**, which the election-cycle total does
 * (App\Models\Contribution::owesFollowUp(), D-122). "The same source" is the
 * contributor row an owner picked, as for Itemization (D-101). Nothing here is
 * legal advice.
 */
final class CalendarYearRecordkeeping
{
    /**
     * "$200", in cents; a contribution must exceed it, not reach it.
     */
    public const int THRESHOLD_CENTS = 20000;

    /**
     * Each contribution's calendar-year aggregate, and whether it must be
     * identified and cannot be, keyed by its id.
     *
     * The aggregate runs in order of receipt, and in order of recording (the id)
     * between contributions received on the same day.
     *
     * @param  list<array{id: int, contributor_id: int, amount_cents: int, received_on: string, employer: string|null, occupation: string|null}>  $contributions
     * @return array<int, array{calendar_year_aggregate_cents: int, identification_required: bool, identification_incomplete: bool}>
     */
    public static function of(array $contributions): array
    {
        usort($contributions, fn (array $a, array $b): int => [$a['received_on'], $a['id']] <=> [$b['received_on'], $b['id']]);

        $running = [];
        $result = [];

        foreach ($contributions as $contribution) {
            $source = $contribution['contributor_id'].'@'.substr($contribution['received_on'], 0, 4);
            $running[$source] = ($running[$source] ?? 0) + $contribution['amount_cents'];

            $required = $running[$source] > self::THRESHOLD_CENTS;

            $result[$contribution['id']] = [
                'calendar_year_aggregate_cents' => $running[$source],
                'identification_required' => $required,
                'identification_incomplete' => $required && ($contribution['employer'] === null || $contribution['occupation'] === null),
            ];
        }

        ksort($result);

        return $result;
    }
}
