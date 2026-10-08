import type { BlastStatus } from './blasts';
import type { ImportStatus } from './supporters';

/**
 * What App\Http\Controllers\DashboardController sends. Each part is absent,
 * not empty, for an operator who may not see the page it repeats.
 */
export type DashboardParts = {
    supporters?: {
        /** Who a message aimed at nobody in particular would reach. */
        mailable: number;
        unsubscribed: number;
        bounced: number;
    };
    blasts?: {
        waiting: {
            id: number;
            subject: string;
            status: Extract<BlastStatus, 'queued' | 'sending'>;
            queued_at: string;
        }[];
        stopped: { id: number; subject: string; finished_at: string }[];
    };
    imports?: {
        waiting: {
            id: number;
            original_filename: string;
            status: Extract<
                ImportStatus,
                'awaiting_mapping' | 'pending' | 'running'
            >;
            created_at: string;
        }[];
        stopped: {
            id: number;
            original_filename: string;
            finished_at: string;
        }[];
    };
    followUps?: { due: number; nearest_due_by: string | null };
};
