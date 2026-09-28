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
 * earliest, which covers everything before its own close of books.
 */
export type ReportFiling = {
    id: number;
    report_type: ReportType;
    covers_from: string | null;
    close_of_books: string;
    filed_on: string;
};
