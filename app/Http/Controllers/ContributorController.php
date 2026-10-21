<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\RecordedFilings;
use App\Models\ContributionCorrection;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\FollowUpRequest;
use App\Models\ReportFiling;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Erasing a contributor (deferral 37): the rows are deleted (D-118), by an
 * owner's explicit act (D-119), once Contributor::retention() says the records
 * are no longer required.
 *
 * **Authority is asked of ContributorPolicy, and erasability of the rule**, in
 * that order, so Staff are refused before anything about the contributor is
 * read, and an owner refused by the rule is told the day the records are kept
 * through, and the amended report that sets it when one does (D-162). **No
 * AuditEvent is written**, as for a contribution (D-101), so deferral 10 stays
 * settled; the erasure keeps no record of the person by design. Nothing here is
 * legal advice.
 */
class ContributorController extends Controller
{
    use AuthorizesRequests;

    /**
     * Delete the contributor's answers, follow-up requests and corrections,
     * then their contributions, then the contributor, in one transaction: the
     * order the schema's `restrictOnDelete` keys require (Phase 14 Step 2
     * check 5, Phase 15 Step 4 check 4).
     *
     * **The contributor row is locked first and the rule read under the
     * lock**, so a contribution recorded for them while the erasure runs either
     * commits before the rule is read, and is counted, or waits for the
     * erasure and then finds no contributor. A correction takes the same lock
     * (Contribution::correct()), because it can move how long they are kept.
     *
     * **The filings are read under a shared lock**, because a correction of one
     * can move that too and never touches a contributor
     * (ReportFiling::correct()), and so can an amended report
     * (ReportFiling::amend()): one being written is waited for and then
     * read, and one that comes later waits for this. Recording a new filing
     * waits for neither.
     */
    public function destroy(Contributor $contributor): RedirectResponse
    {
        $this->authorize('delete', $contributor);

        DB::transaction(function () use ($contributor): void {
            $locked = Contributor::query()->whereKey($contributor->id)->lockForUpdate()->firstOrFail();
            $filings = ReportFiling::query()->sharedLock()->with(['corrections', 'amendments'])->get();
            $retention = $locked->retention(new RecordedFilings(array_values($filings->all())), now()->format('Y-m-d'));

            if (! $retention['erasable']) {
                $refusal = match (true) {
                    ($retention['earlier_filing']['covered'] ?? null) === false => __('A report filing was recorded as closing :closed until it was corrected :corrected, which left a contribution from this contributor covered by no recorded report. These records are kept until a later report is recorded.', [
                        'closed' => $retention['earlier_filing']['close_of_books'],
                        'corrected' => $retention['earlier_filing']['corrected_on'],
                    ]),
                    ($retention['earlier_date']['covered'] ?? null) === false => __('An earlier date of receipt, :date, is not yet covered by a recorded report.', ['date' => $retention['earlier_date']['received_on']]),
                    $retention['uncovered'] => __('A contribution from this contributor is not yet covered by a recorded report.'),
                    $retention['earlier_filing'] !== null => __('These records are kept through :date, because a report filing was recorded as closing :closed and filed :filed until it was corrected :corrected.', [
                        'date' => $retention['kept_through'],
                        'closed' => $retention['earlier_filing']['close_of_books'],
                        'filed' => $retention['earlier_filing']['filed_on'],
                        'corrected' => $retention['earlier_filing']['corrected_on'],
                    ]),
                    default => __('These records are kept through :date.', ['date' => $retention['kept_through']]),
                };

                // Whichever day it is, an amended report may be what sets it.
                if (! $retention['uncovered'] && $retention['kept_by'] !== null && $retention['amended_on'] !== null) {
                    $refusal .= ' '.__('The report closing :closed and filed :filed was filed again on :amended to amend it.', [
                        'closed' => $retention['kept_by']['close_of_books'],
                        'filed' => $retention['kept_by']['filed_on'],
                        'amended' => $retention['amended_on'],
                    ]);
                }

                throw ValidationException::withMessages(['contributor' => $refusal]);
            }

            ContributorAnswer::query()->where('contributor_id', $locked->id)->delete();
            FollowUpRequest::query()->whereIn('contribution_id', $locked->contributions()->select('id'))->delete();
            ContributionCorrection::query()->whereIn('contribution_id', $locked->contributions()->select('id'))->delete();
            $locked->contributions()->delete();
            $locked->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Contributor erased.')]);

        return to_route('contributions.index');
    }
}
