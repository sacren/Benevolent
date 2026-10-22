<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\RecordedFilings;
use App\Http\Requests\Donations\RecordReportFilingAmendmentRequest;
use App\Models\Contributor;
use App\Models\ReportFiling;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recording that a report already recorded was filed again to amend it, and
 * the day (D-156). Owners record one, Staff do not. One is neither corrected
 * nor removed (D-161), so there is no route for either.
 *
 * **Authority is asked of ReportFilingPolicy's `amend`**, for
 * ContributionController's reason. **The filing is bound from the route in the
 * campaign the Host header names**
 * (tests/Tenancy/CampaignReportFilingAmendmentFormTest.php). **No AuditEvent
 * is written, and the amended report does not say who recorded it** (D-145), so
 * deferral 10 stays settled. Nothing here is legal advice.
 */
class ReportFilingAmendmentController extends Controller
{
    use AuthorizesRequests;

    /**
     * Show the form, naming the filing as it stands.
     */
    public function create(ReportFiling $filing): Response
    {
        $this->authorize('amend', $filing);

        return Inertia::render('report-filings/amendments/Create', [
            'filing' => ['id' => $filing->id, ...$filing->typed()],
        ]);
    }

    /**
     * Record the day, and tell the owner how many contributors' last day of
     * keeping it moved (D-162).
     *
     * The filings are read in the writer's transaction, while its lock still
     * holds the row. The counting comes after, and keeps nobody waiting.
     */
    public function store(RecordReportFilingAmendmentRequest $request, ReportFiling $filing): RedirectResponse
    {
        $this->authorize('amend', $filing);

        $filedOn = $request->filedOn();

        $filings = DB::transaction(function () use ($filing, $filedOn): array {
            if (! $filing->amend($filedOn)) {
                throw ValidationException::withMessages([
                    'filed_on' => __('An amended report filed on that day is already recorded for this filing.'),
                ]);
            }

            return array_values(ReportFiling::query()->with(['corrections', 'amendments'])->get()->all());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Amended report recorded. Contributors whose last day of keeping moved: :count.', [
            'count' => $this->contributorsMoved($filing, $filedOn, $filings),
        ])]);

        return to_route('report-filings.index');
    }

    /**
     * How many contributors' last day of keeping is not the one it was before
     * this day was recorded for this filing. Both are read from the same rows,
     * so nothing another owner records meanwhile is counted.
     *
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded, with its corrections and amended reports
     */
    private function contributorsMoved(ReportFiling $amended, string $filedOn, array $filings): int
    {
        $before = new RecordedFilings(array_map(
            fn (ReportFiling $filing): ReportFiling => $filing->is($amended) ? $filing->withoutAmendment($filedOn) : $filing,
            $filings,
        ));

        return Contributor::countMoved($before, new RecordedFilings($filings));
    }
}
