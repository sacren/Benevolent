<?php

declare(strict_types=1);

namespace App\Donations;

/**
 * The reports a House candidate's committee files (D-116), and only those.
 *
 * Read at Phase 14 Step 2 (2026-12-21) from
 * https://www.fec.gov/help-candidates-and-committees/filing-reports/quarterly-reports/,
 * https://www.fec.gov/help-candidates-and-committees/filing-reports/pre-election-reports/
 * and 11 CFR 104.5: the quarterly reports due *"April 15, July 15, and
 * October 15"*, the year-end report due *"January 31 of the following calendar
 * year"*, pre-election reports for *"any primary, runoff or general
 * election"*, and *"a pre-general and a post-general report"* in election
 * years. An amended report is no type of its own: it is a day recorded beside
 * the filing it amends (D-158). Nothing here is legal advice.
 */
enum ReportType: string
{
    case AprilQuarterly = 'april_quarterly';

    case JulyQuarterly = 'july_quarterly';

    case OctoberQuarterly = 'october_quarterly';

    case YearEnd = 'year_end';

    /**
     * Before any primary, runoff or general election.
     */
    case PreElection = 'pre_election';

    case PostGeneral = 'post_general';
}
