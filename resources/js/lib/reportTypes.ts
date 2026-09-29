import type { ReportType } from '@/types';

/*
 * How each report a House committee files is named on a page (D-116). Lifted
 * here when the contributions list became its second reader, beside the
 * report filings list, so the two cannot name one report two ways.
 */
export const reportTypeLabels: Record<ReportType, string> = {
    april_quarterly: 'April quarterly',
    july_quarterly: 'July quarterly',
    october_quarterly: 'October quarterly',
    year_end: 'Year-end',
    pre_election: 'Pre-election',
    post_general: 'Post-general',
};
