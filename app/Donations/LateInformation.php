<?php

declare(strict_types=1);

namespace App\Donations;

/**
 * Whether a contributor's occupation or employer arrived after the report that
 * disclosed their contribution was filed, and on which days: the rule the
 * fifth donations slice computes (D-125).
 *
 * Read at Phase 15 Step 4 (2026-12-25, Title 11 as of 2026-12-22) from 11 CFR
 * 104.7(b)(4): "(i) If any of the contributor information is received after
 * the contribution has been disclosed on a regularly scheduled report, the
 * political committee shall either: (A) File with its next regularly scheduled
 * report, an amended memo Schedule A ...; or (B) File on or before its next
 * regularly scheduled reporting date, amendments to the report(s) originally
 * disclosing the contribution(s)", and "(ii) ... political committees are not
 * required to file amendments to reports covering previous election cycles."
 * The fec.gov best-efforts page, section "Requirements for all committees",
 * says "after the contribution has been disclosed on a report", so any
 * recorded filing counts, and "only required to submit the information for
 * contributions received during the current two-year election cycle". For a
 * House committee that is App\Donations\HouseElectionCycle's cycle: "the most
 * recent two years in the current election cycle" (65 FR 42619, July 11, 2000).
 *
 * **"Disclosed" is inferred from dates**: the product holds no report's
 * contents, so a contribution counts as disclosed on the recorded filing whose
 * period covers its receipt (App\Donations\RecordRetention), once itemized.
 * **Read and not settled:** information received on the filing date itself,
 * which this does not call late, and the day "current" is judged on, which
 * this takes to be the day the information arrived. So a contribution first
 * reported after its election is never called affected. Whether the committee
 * then reported the information is not recorded (D-128). An amended report can
 * be, but not what it amended, so none takes these days away (D-160). Nothing
 * here is legal advice.
 */
final class LateInformation
{
    /**
     * The days, once each and in order, on which information arrived after the
     * filing and inside the contribution's own election cycle.
     *
     * @param  string  $receivedOn  the contribution's date of receipt, `Y-m-d`
     * @param  bool  $itemized  whether App\Donations\Itemization itemizes it
     * @param  string|null  $filedOn  the covering report's filing date, or null when no recorded report covers it
     * @param  list<string>  $arrivedOn  the days an answer supplied a disclosure the contribution lacked
     * @return list<string>
     */
    public static function of(string $receivedOn, bool $itemized, ?string $filedOn, array $arrivedOn): array
    {
        if (! $itemized || $filedOn === null) {
            return [];
        }

        $cycle = HouseElectionCycle::containing($receivedOn);

        $late = array_filter($arrivedOn, fn (string $day): bool => $day > $filedOn
            && $cycle !== null
            && $day <= $cycle->endsOn);

        sort($late);

        return array_values(array_unique($late));
    }
}
