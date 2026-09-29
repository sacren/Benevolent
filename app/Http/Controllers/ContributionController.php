<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\BestEffortsFollowUp;
use App\Donations\CalendarYearRecordkeeping;
use App\Donations\Itemization;
use App\Http\Requests\Donations\RecordContributionRequest;
use App\Models\Contribution;
use App\Models\Contributor;
use App\Models\FollowUpRequest;
use App\Models\ReportFiling;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The contributions a campaign received, and recording one (D-101): owners
 * record and list, Staff neither.
 *
 * **Authority is asked of ContributionPolicy**, never of a permission string and
 * never of a `can:` middleware on the route, for the reason every controller
 * here gives: the ability a route checks and the ability its action performs
 * cannot drift apart.
 *
 * **Props are built field by field, never whole models**, so a column added to
 * `contributors` later reaches the page only when somebody chooses to send it.
 *
 * **No AuditEvent is written per contribution** (D-101), so ordinary work does
 * not grow the audit trail and deferral 10 does not fire. Nothing here is legal
 * advice.
 */
class ContributionController extends Controller
{
    use AuthorizesRequests;

    /**
     * Every contribution, newest receipt first, each with its contributor, the
     * cycle-to-date aggregate and itemization App\Donations\Itemization
     * computes, and the calendar-year aggregate and identification
     * App\Donations\CalendarYearRecordkeeping computes, and the best-efforts
     * follow-up App\Donations\BestEffortsFollowUp computes from that
     * identification and the requests recorded, in the order they were made
     * (D-113).
     *
     * **Unpaginated, because the rule needs every row.** The aggregate for one
     * contribution depends on every earlier one from the same source in its
     * cycle, so the whole table is read once and the rule run over it. Trigger
     * to revisit: the first campaign whose contributions page is slow to
     * answer, measured, at which point the aggregate is what moves, not the
     * page size.
     */
    public function index(): Response
    {
        $this->authorize('viewAny', Contribution::class);

        $contributions = Contribution::query()
            ->with(['contributor.contributions', 'followUpRequests' => fn ($requests) => $requests->orderBy('requested_on')->orderBy('id')])
            ->orderByDesc('received_on')
            ->orderByDesc('id')
            ->get();

        $itemization = Itemization::of(array_values($contributions->map(fn (Contribution $contribution): array => [
            'id' => $contribution->id,
            'contributor_id' => $contribution->contributor_id,
            'amount_cents' => $contribution->amount_cents,
            'received_on' => $contribution->received_on->format('Y-m-d'),
        ])->all()));

        $recordkeeping = CalendarYearRecordkeeping::of(array_values($contributions->map(
            fn (Contribution $contribution): array => $contribution->recordkeepingInput(),
        )->all()));

        $today = now()->format('Y-m-d');

        $filings = array_values(ReportFiling::query()->get()->all());
        $retention = [];
        foreach ($contributions->pluck('contributor')->unique('id') as $contributor) {
            $rule = $contributor->retention($filings, $today);
            $retention[$contributor->id] = [
                'kept_through' => $rule['kept_through'],
                'kept_by' => $rule['kept_by'] === null ? null : [
                    'report_type' => $rule['kept_by']->report_type->value,
                    'close_of_books' => $rule['kept_by']->close_of_books->format('Y-m-d'),
                    'filed_on' => $rule['kept_by']->filed_on->format('Y-m-d'),
                ],
                'erasable' => $rule['erasable'],
            ];
        }

        return Inertia::render('contributions/Index', [
            'contributions' => $contributions->map(function (Contribution $contribution) use ($itemization, $recordkeeping, $retention, $today): array {
                $followUp = BestEffortsFollowUp::of(
                    $contribution->received_on->format('Y-m-d'),
                    $recordkeeping[$contribution->id]['identification_incomplete'],
                    array_values($contribution->followUpRequests->map(fn (FollowUpRequest $request): array => [
                        'requested_on' => $request->requested_on->format('Y-m-d'),
                        'method' => $request->method,
                        'envelope_enclosed' => $request->envelope_enclosed,
                    ])->all()),
                    $today,
                );

                return [
                    'id' => $contribution->id,
                    'amount_cents' => $contribution->amount_cents,
                    'received_on' => $contribution->received_on->format('Y-m-d'),
                    ...$itemization[$contribution->id],
                    ...$recordkeeping[$contribution->id],
                    'follow_up_due_by' => $followUp['follow_up_due_by'],
                    'follow_up' => $followUp['follow_up'],
                    'follow_up_requests' => array_values($contribution->followUpRequests->values()->map(fn (FollowUpRequest $request, int $index): array => [
                        'id' => $request->id,
                        'requested_on' => $request->requested_on->format('Y-m-d'),
                        'method' => $request->method->value,
                        'envelope_enclosed' => $request->envelope_enclosed,
                        'memo' => $request->memo,
                        'meets_rule' => $followUp['requests_meeting_the_rule'][$index],
                    ])->all()),
                    'contributor' => [
                        'id' => $contribution->contributor->id,
                        'name' => $contribution->contributor->name,
                        'mailing_address' => $contribution->contributor->mailing_address,
                        'employer' => $contribution->contributor->employer,
                        'occupation' => $contribution->contributor->occupation,
                        'retention' => $retention[$contribution->contributor_id],
                    ],
                ];
            })->values()->all(),
        ]);
    }

    /**
     * Show the form, offering the contributors already recorded by name, with
     * the address that tells two of one name apart.
     */
    public function create(): Response
    {
        $this->authorize('create', Contribution::class);

        return Inertia::render('contributions/Create', [
            'contributors' => Contributor::query()
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name', 'mailing_address'])
                ->map(fn (Contributor $contributor): array => [
                    'id' => $contributor->id,
                    'name' => $contributor->name,
                    'mailing_address' => $contributor->mailing_address,
                ])
                ->all(),
        ]);
    }

    /**
     * Record a contribution, making its contributor first when the form names
     * a new one; both rows or neither.
     */
    public function store(RecordContributionRequest $request): RedirectResponse
    {
        $this->authorize('create', Contribution::class);

        DB::transaction(function () use ($request): void {
            $contributor = ($new = $request->newContributor()) === null
                ? Contributor::query()->findOrFail((int) $request->validated('contributor_id'))
                : Contributor::query()->create($new);

            $contributor->contributions()->create($request->contribution());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Contribution recorded.')]);

        return to_route('contributions.index');
    }
}
