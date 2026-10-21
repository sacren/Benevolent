<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\RecordedFilings;
use App\Donations\ReportType;
use App\Http\Requests\Donations\CorrectReportFilingRequest;
use App\Models\Contributor;
use App\Models\ReportFiling;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Putting right a report filing that was typed wrong (D-149): its type, its
 * close of books or its filing date. Owners correct, Staff do not.
 *
 * **Authority is asked of ReportFilingPolicy's `update`**, for
 * ContributionController's reason. **The filing is bound from the route in the
 * campaign the Host header names**
 * (tests/Tenancy/CampaignReportFilingCorrectionFormTest.php). **No AuditEvent
 * is written, and the correction does not say who made it** (D-145), so
 * deferral 10 stays settled. Nothing here is legal advice.
 */
class ReportFilingCorrectionController extends Controller
{
    use AuthorizesRequests;

    /**
     * Show the form, holding the filing as it stands.
     */
    public function create(ReportFiling $filing): Response
    {
        $this->authorize('update', $filing);

        return Inertia::render('report-filings/corrections/Create', [
            'filing' => ['id' => $filing->id, ...$filing->typed()],
            'report_types' => array_map(fn (ReportType $type): string => $type->value, ReportType::cases()),
        ]);
    }

    /**
     * Correct the filing, keeping the values it held, and tell the owner how
     * many contributors' last day of keeping moved (D-152).
     *
     * The filings are read in the correction's transaction, while its lock
     * still holds the row, so the last correction on it is this one. The
     * counting comes after, and keeps nobody waiting.
     */
    public function store(CorrectReportFilingRequest $request, ReportFiling $filing): RedirectResponse
    {
        $this->authorize('update', $filing);

        ['report_type' => $type, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn] = $request->reportFiling();

        $filings = DB::transaction(function () use ($filing, $type, $closeOfBooks, $filedOn): array {
            if (! $filing->correct($type, $closeOfBooks, $filedOn)) {
                throw ValidationException::withMessages([
                    'filing' => __('This report filing already has that type, that close of books and that date filed.'),
                ]);
            }

            return array_values(ReportFiling::query()->with(['corrections', 'amendments'])->get()->all());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Report filing corrected. Contributors whose last day of keeping moved: :count.', [
            'count' => $this->contributorsMoved($filing, $filings),
        ])]);

        return to_route('report-filings.index');
    }

    /**
     * How many contributors' last day of keeping is not the one it was before
     * this filing's last correction. Both are read from the same rows, so
     * nothing another owner records meanwhile is counted. One who had no last
     * day, or has none now, is compared as such.
     *
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded, with its corrections
     */
    private function contributorsMoved(ReportFiling $corrected, array $filings): int
    {
        $now = new RecordedFilings($filings);
        $before = new RecordedFilings(array_map(
            fn (ReportFiling $filing): ReportFiling => $filing->is($corrected) ? $filing->beforeLastCorrection() : $filing,
            $filings,
        ));
        $today = now()->format('Y-m-d');

        return Contributor::query()->with('contributions.corrections')->get()
            ->filter(fn (Contributor $contributor): bool => $contributor->lastDayKept($before, $today) !== $contributor->lastDayKept($now, $today))
            ->count();
    }
}
