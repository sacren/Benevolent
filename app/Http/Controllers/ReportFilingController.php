<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\ReportType;
use App\Http\Requests\Donations\RecordReportFilingRequest;
use App\Models\ReportFiling;
use App\Models\ReportFilingCorrection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The reports a campaign filed, and recording one (D-116): owners record and
 * list, Staff neither. Putting one right is
 * ReportFilingCorrectionController's, and recording that one was filed again to
 * amend it ReportFilingAmendmentController's.
 *
 * **Authority is asked of ReportFilingPolicy**, for ContributionController's
 * reason. **Props are built field by field.** **No AuditEvent is written**, as
 * for a contribution (D-101), so deferral 10 stays settled. Deleting a filing is
 * not offered (D-154). Nothing here is legal advice.
 */
class ReportFilingController extends Controller
{
    use AuthorizesRequests;

    /**
     * Every filing in close-of-books order, each with the first day of the
     * period it covers: the day after the previous close of books, or null
     * for the earliest, which covers everything before its own (fec.gov, 2026
     * quarterly filers, read 2026-12-21). Each is listed by the values that
     * stand, with every earlier one and the day it was replaced (D-153), and every day
     * it was filed again to amend it, in date order (D-156).
     */
    public function index(): Response
    {
        $this->authorize('viewAny', ReportFiling::class);

        $previous = null;
        $filings = [];

        foreach (ReportFiling::query()->with(['corrections', 'amendments'])->orderBy('close_of_books')->get() as $filing) {
            $filings[] = [
                'id' => $filing->id,
                'report_type' => $filing->report_type->value,
                'covers_from' => $previous?->addDay()->format('Y-m-d'),
                'close_of_books' => $filing->close_of_books->format('Y-m-d'),
                'filed_on' => $filing->filed_on->format('Y-m-d'),
                'amended_on' => $filing->amendedOn(),
                'corrections' => array_values($filing->corrections->map(fn (ReportFilingCorrection $correction): array => [
                    'id' => $correction->id,
                    ...$correction->typed(),
                    'corrected_on' => $correction->correctedOn(),
                ])->all()),
            ];
            $previous = $filing->close_of_books->toImmutable();
        }

        return Inertia::render('report-filings/Index', [
            'filings' => $filings,
        ]);
    }

    /**
     * Show the form, offering the reports a House committee files.
     */
    public function create(): Response
    {
        $this->authorize('create', ReportFiling::class);

        return Inertia::render('report-filings/Create', [
            'report_types' => array_map(fn (ReportType $type): string => $type->value, ReportType::cases()),
        ]);
    }

    /**
     * Record the filing.
     */
    public function store(RecordReportFilingRequest $request): RedirectResponse
    {
        $this->authorize('create', ReportFiling::class);

        ReportFiling::query()->create($request->reportFiling());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Report filing recorded.')]);

        return to_route('report-filings.index');
    }
}
