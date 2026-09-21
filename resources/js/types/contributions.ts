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
};

/**
 * One contribution, with the election cycle its date of receipt falls in and
 * the cycle-to-date aggregate from its contributor, including itself, as
 * App\Donations\Itemization computes them. `itemized` is that aggregate over
 * $200. Beside it, the calendar-year-to-date aggregate, whether the records
 * must identify the contribution by occupation and employer, and whether its
 * contributor lacks either while they must (D-111), as
 * App\Donations\CalendarYearRecordkeeping computes them. Amounts are whole
 * cents.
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
    contributor: ContributionSource;
};

/** A contributor the form offers, with the address that tells two of one name apart. */
export type ContributorChoice = {
    id: number;
    name: string;
    mailing_address: string;
};
