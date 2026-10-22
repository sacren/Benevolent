/**
 * The reports a House committee files, as App\Donations\ReportType names
 * them (D-116).
 */
export type ReportType =
    | 'april_quarterly'
    | 'july_quarterly'
    | 'october_quarterly'
    | 'year_end'
    | 'pre_election'
    | 'post_general';

/**
 * One report the campaign filed, with the first day of the period it covers:
 * the day after the previous recorded close of books, or null for the
 * earliest, which covers everything before its own close of books. The type
 * and the dates are as they stand; `corrections` holds every earlier set, in
 * the order they were replaced (D-150), and `amended_on` every day the report
 * was filed again to amend it, in date order (D-156).
 */
export type ReportFiling = {
    id: number;
    report_type: ReportType;
    covers_from: string | null;
    close_of_books: string;
    filed_on: string;
    amended_on: string[];
    corrections: ReportFilingCorrection[];
};

/**
 * The type, the close of books and the filing date a filing held until the day
 * they were corrected. The first of them is what was first typed.
 */
export type ReportFilingCorrection = {
    id: number;
    report_type: ReportType;
    close_of_books: string;
    filed_on: string;
    corrected_on: string;
};

/**
 * The filing the correction form and the amended report form name, holding
 * what stands.
 */
export type FilingSubject = {
    id: number;
    report_type: ReportType;
    close_of_books: string;
    filed_on: string;
};
