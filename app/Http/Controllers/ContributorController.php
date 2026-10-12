<?php

declare(strict_types=1);

namespace App\Http\Controllers;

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
 * through. **No AuditEvent is written**, as for a contribution (D-101), so
 * deferral 10 stays settled; the erasure keeps no record of the person by
 * design. Nothing here is legal advice.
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
     */
    public function destroy(Contributor $contributor): RedirectResponse
    {
        $this->authorize('delete', $contributor);

        DB::transaction(function () use ($contributor): void {
            $locked = Contributor::query()->whereKey($contributor->id)->lockForUpdate()->firstOrFail();
            $retention = $locked->retention(array_values(ReportFiling::query()->get()->all()), now()->format('Y-m-d'));

            if (! $retention['erasable']) {
                throw ValidationException::withMessages([
                    'contributor' => match (true) {
                        ($retention['earlier_date']['covered'] ?? null) === false => __('An earlier date of receipt, :date, is not yet covered by a recorded report.', ['date' => $retention['earlier_date']['received_on']]),
                        $retention['uncovered'] => __('A contribution from this contributor is not yet covered by a recorded report.'),
                        default => __('These records are kept through :date.', ['date' => $retention['kept_through']]),
                    },
                ]);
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
