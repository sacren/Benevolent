import type { ReportType } from './report-filings';

/**
 * A contributor as the contributions list shows them: the disclosures fec.gov
 * lists for an itemized contribution from an individual (D-101). A null
 * employer or occupation was not given, which best efforts makes lawful, and
 * reads the same as a question never asked.
 */
export type ContributionSource = {
    id: number;
    name: string;
    mailing_address: string;
    employer: string | null;
    occupation: string | null;
    retention: ContributorRetention;
};

/**
 * How long a contributor's records are kept, as App\Donations\RecordRetention
 * computes it from every contribution and the recorded filings: through the
 * third anniversary of the latest covering report's filing date, `kept_by`,
 * and erasable the day after (deferral 37). Both null when no recorded report
 * covers any contribution yet; `erasable` is false while any contribution is
 * uncovered.
 */
export type ContributorRetention = {
    kept_through: string | null;
    kept_by: {
        report_type: ReportType;
        close_of_books: string;
        filed_on: string;
    } | null;
    erasable: boolean;
};

/**
 * One contribution, with the election cycle its date of receipt falls in and
 * the cycle-to-date aggregate from its contributor, including itself, as
 * App\Donations\Itemization computes them. `itemized` is that aggregate over
 * $200. Beside it, the calendar-year-to-date aggregate, whether the records
 * must identify the contribution by occupation and employer, and whether its
 * contributor lacks either while they must (D-111), as
 * App\Donations\CalendarYearRecordkeeping computes them, and its best-efforts
 * follow-up with the requests recorded for it (D-113). The follow-up goes by
 * the election-cycle aggregate, not the calendar year's, so it and
 * `identification_incomplete` can disagree either way (D-122). Amounts are
 * whole cents.
 */
export type Contribution = {
    id: number;
    amount_cents: number;
    received_on: string;
    cycle: number;
    aggregate_cents: number;
    itemized: boolean;
    calendar_year_aggregate_cents: number;
    identification_required: boolean;
    identification_incomplete: boolean;
    follow_up_due_by: string | null;
    follow_up: FollowUpStatus;
    follow_up_requests: FollowUpRecord[];
    contributor: ContributionSource;
};

/** How a best-efforts follow-up request was made: the fec.gov page's three ways. */
export type FollowUpMethod = 'telephone' | 'mail' | 'email';

/**
 * Whether a contribution's best-efforts follow-up is owed and met (D-113), as
 * App\Donations\BestEffortsFollowUp computes it: `not_owed` unless the
 * contributor's election-cycle total is over $200 and their occupation or
 * employer is missing (D-122), `met` when a request met the rule, otherwise
 * `due` through the due date and `missed` after it.
 */
export type FollowUpStatus = 'not_owed' | 'due' | 'met' | 'missed';

/**
 * A follow-up request recorded for a contribution, and whether it met the
 * rule: made within 30 days of receipt and, if mailed, with a pre-addressed
 * envelope. `envelope_enclosed` is null for a request not mailed.
 */
export type FollowUpRecord = {
    id: number;
    requested_on: string;
    method: FollowUpMethod;
    envelope_enclosed: boolean | null;
    memo: string | null;
    meets_rule: boolean;
};

/**
 * The contribution the follow-up form names. `follow_up_due_by` is null when
 * it owes no follow-up, which the form says and the server refuses.
 */
export type FollowUpSubject = {
    id: number;
    amount_cents: number;
    received_on: string;
    contributor_name: string;
    follow_up_due_by: string | null;
};

/** A contributor the form offers, with the address that tells two of one name apart. */
export type ContributorChoice = {
    id: number;
    name: string;
    mailing_address: string;
};
