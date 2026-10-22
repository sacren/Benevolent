import type { ReportType } from './report-filings';

/**
 * A contributor as the contributions list shows them: the disclosures fec.gov
 * lists for an itemized contribution from an individual (D-101). The employer
 * and occupation are as they stand, an answer's included (D-123); null means
 * neither the contributor's row nor any answer gave it, which best efforts
 * makes lawful. `answerable` is whether the row itself lacks either, which is
 * all an answer can supply (D-126).
 */
export type ContributionSource = {
    id: number;
    name: string;
    mailing_address: string;
    employer: string | null;
    occupation: string | null;
    answerable: boolean;
    answers: ContributorAnswer[];
    retention: ContributorRetention;
};

/**
 * What a contributor answered when asked, in the order it arrived: one
 * disclosure, both, or a refusal, which supplies neither (D-124).
 */
export type ContributorAnswer = {
    id: number;
    received_on: string;
    declined: boolean;
    occupation: string | null;
    employer: string | null;
};

/**
 * The contributor the answer form names, with what their row lacks and the day
 * of their first contribution, before which no answer can have arrived.
 */
export type AnswerSubject = {
    id: number;
    name: string;
    missing: ('occupation' | 'employer')[];
    first_received_on: string | null;
};

/**
 * The recorded report that covers a contribution and was filed before
 * information the contribution lacked arrived, with the days it did (D-125).
 * `amended_on` is each day it was filed again on the first of them or later,
 * which says nothing of what was amended (D-160).
 */
export type FiledBeforeAnswer = {
    report_type: ReportType;
    filed_on: string;
    arrived_on: string[];
    amended_on: string[];
};

/**
 * How long a contributor's records are kept, as App\Donations\RecordRetention
 * computes it from every date every contribution ever had (D-142) and the
 * recorded filings: through the third anniversary of the latest covering
 * report's filing date, `kept_by`, or of `amended_on`, the day that report was
 * filed again to amend it, when that is later and so sets the last day (D-159);
 * and erasable the day after (deferral 37).
 * All three null when no recorded report covers any contribution yet; `erasable` is
 * false while any of those dates is uncovered. `earlier_date` is a date since
 * corrected that keeps the records longer than the dates that stand would, and
 * whether a recorded report covers it. `earlier_filing` is the same for a
 * report filing since corrected (D-151): the values it held, the day they were
 * corrected, and whether every contribution was then covered.
 * `amendment_unread` is whether a report covering a corrected contribution was
 * filed before the correction: no FEC rule was found that says whether an
 * amended one starts the three years again, and an FEC workshop paper suggests
 * that it does (App\Models\Contributor::retention()). `amended_since` is the
 * day of each amended one recorded and filed on the day of the correction or
 * later (D-160).
 */
export type ContributorRetention = {
    kept_through: string | null;
    kept_by: {
        report_type: ReportType;
        close_of_books: string;
        filed_on: string;
    } | null;
    amended_on: string | null;
    erasable: boolean;
    earlier_date: { received_on: string; covered: boolean } | null;
    earlier_filing: {
        report_type: ReportType;
        close_of_books: string;
        filed_on: string;
        corrected_on: string;
        covered: boolean;
    } | null;
    amendment_unread: boolean;
    amended_since: string[];
};

/**
 * The amount and the date of receipt a contribution held until the day they
 * were corrected (D-140). The first of them is what was first typed.
 */
export type ContributionCorrection = {
    id: number;
    amount_cents: number;
    received_on: string;
    corrected_on: string;
};

/**
 * The recorded reports that cover a date a corrected contribution ever had and
 * were filed before the day of its last correction (D-144). Never that one was
 * wrong: the product holds no report's contents. `amended_on` is each day it
 * was filed again on the day of that correction or later, which does not say
 * that the correction is what was amended (D-160).
 */
export type FiledBeforeCorrection = {
    corrected_on: string;
    reports: {
        report_type: ReportType;
        filed_on: string;
        amended_on: string[];
    }[];
};

/**
 * One contribution, with the election cycle its date of receipt falls in and
 * the cycle-to-date aggregate from its contributor, including itself, as
 * App\Donations\Itemization computes them. `itemized` is that aggregate over
 * $200. Beside it, the calendar-year-to-date aggregate, whether the records
 * must identify the contribution by occupation and employer, and whether the
 * campaign still lacks either while they must (D-111), as
 * App\Donations\CalendarYearRecordkeeping computes them, and its best-efforts
 * follow-up with the requests recorded for it (D-113). The follow-up goes by
 * the election-cycle aggregate, not the calendar year's, so it and
 * `identification_incomplete` can disagree either way (D-122). Amounts are
 * whole cents.
 *
 * The amount and date are as they stand, and every computed value reads them
 * (D-141). `first_typed_follow_up` is what the follow-up read with the values
 * first typed, on the day they were first corrected; null when they never were.
 */
export type Contribution = {
    id: number;
    amount_cents: number;
    received_on: string;
    corrections: ContributionCorrection[];
    cycle: number;
    aggregate_cents: number;
    itemized: boolean;
    calendar_year_aggregate_cents: number;
    identification_required: boolean;
    identification_incomplete: boolean;
    follow_up_due_by: string | null;
    follow_up: FollowUpStatus;
    follow_up_requests: FollowUpRecord[];
    filed_before_answer: FiledBeforeAnswer | null;
    first_typed_follow_up: {
        follow_up: FollowUpStatus;
        read_on: string;
    } | null;
    filed_before_correction: FiledBeforeCorrection | null;
    contributor: ContributionSource;
};

/** How a best-efforts follow-up request was made: the fec.gov page's three ways. */
export type FollowUpMethod = 'telephone' | 'mail' | 'email';

/**
 * Whether a contribution's best-efforts follow-up is owed and met (D-113), as
 * App\Donations\BestEffortsFollowUp computes it: `not_owed` unless the
 * contributor's election-cycle total is over $200 and their occupation or
 * employer was missing when it was received (D-122, D-123), `met` when a
 * request met the rule, `answered` when all of it arrived within the 30 days
 * before one did (D-130), otherwise `due` through the due date and `missed`
 * after it.
 */
export type FollowUpStatus = 'not_owed' | 'due' | 'met' | 'answered' | 'missed';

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

/** The contribution the correction form names, holding what stands. */
export type CorrectionSubject = {
    id: number;
    amount_cents: number;
    received_on: string;
    contributor_name: string;
};

/** A contributor the form offers, with the address that tells two of one name apart. */
export type ContributorChoice = {
    id: number;
    name: string;
    mailing_address: string;
};
