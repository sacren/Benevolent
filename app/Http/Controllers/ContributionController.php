<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\CalendarYearRecordkeeping;
use App\Donations\Itemization;
use App\Donations\LateInformation;
use App\Donations\RecordedFilings;
use App\Donations\RecordRetention;
use App\Http\Requests\Donations\RecordContributionRequest;
use App\Models\Contribution;
use App\Models\ContributionCorrection;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use App\Models\FollowUpRequest;
use App\Models\ReportFiling;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The contributions a campaign received, and recording one (D-101): owners
 * record and list, Staff neither. Putting one right is
 * ContributionCorrectionController's.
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
     * follow-up App\Donations\BestEffortsFollowUp computes from
     * Contribution::owesFollowUp() and the requests recorded, in the order
     * they were made (D-113). The follow-up is owed by the election-cycle
     * total, not by the calendar-year identification beside it (D-122).
     *
     * The occupation and employer are as they stand, an answer's included, and
     * each answer is listed (D-123). `filed_before_answer` names the recorded
     * report that covers the contribution when App\Donations\LateInformation
     * says information arrived after it was filed (D-125).
     *
     * Every rule reads the amount and date as they stand (D-141). A corrected
     * contribution also carries each earlier pair, what its follow-up read as
     * first typed, and `filed_before_correction`, the recorded reports
     * Contribution::filedBeforeCorrection() names (D-144). **Nothing about
     * reports is worked out for one never corrected**, which is most of the
     * page's added cost (D-140).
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
            ->with(['corrections', 'contributor.contributions.corrections', 'contributor.answers', 'followUpRequests' => fn ($requests) => $requests->orderBy('requested_on')->orderBy('id')])
            ->orderByDesc('received_on')
            ->orderByDesc('id')
            ->get();

        $itemization = Itemization::of(array_values($contributions->map(
            fn (Contribution $contribution): array => $contribution->itemizationInput(),
        )->all()));

        $recordkeeping = CalendarYearRecordkeeping::of(array_values($contributions->map(
            fn (Contribution $contribution): array => $contribution->recordkeepingInput(),
        )->all()));

        $today = now()->format('Y-m-d');

        $filings = array_values(ReportFiling::query()->with(['corrections', 'amendments'])->get()->all());
        $recorded = new RecordedFilings($filings);
        $retention = [];
        foreach ($contributions->pluck('contributor')->unique('id') as $contributor) {
            $rule = $contributor->retention($recorded, $today);
            $retention[$contributor->id] = [
                'kept_through' => $rule['kept_through'],
                'kept_by' => $rule['kept_by'],
                'amended_on' => $rule['amended_on'],
                'erasable' => $rule['erasable'],
                'earlier_date' => $rule['earlier_date'],
                'earlier_filing' => $rule['earlier_filing'],
                'amendment_unread' => $rule['amendment_unread'],
                'amended_since' => $rule['amended_since'],
            ];
        }

        return Inertia::render('contributions/Index', [
            'contributions' => $contributions->map(function (Contribution $contribution) use ($itemization, $recordkeeping, $retention, $filings, $today): array {
                $followUp = $contribution->followUp($today);

                return [
                    'id' => $contribution->id,
                    ...$contribution->typed(),
                    'corrections' => array_values($contribution->corrections->map(fn (ContributionCorrection $correction): array => [
                        'id' => $correction->id,
                        'amount_cents' => $correction->amount_cents,
                        'received_on' => $correction->received_on->format('Y-m-d'),
                        'corrected_on' => $correction->correctedOn(),
                    ])->all()),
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
                    'filed_before_answer' => $this->filedBeforeAnswer($contribution, $itemization[$contribution->id]['itemized'], $filings, $today),
                    'first_typed_follow_up' => $contribution->firstTypedFollowUp(),
                    'filed_before_correction' => $this->filedBeforeCorrection($contribution, $filings),
                    'contributor' => [
                        'id' => $contribution->contributor->id,
                        'name' => $contribution->contributor->name,
                        'mailing_address' => $contribution->contributor->mailing_address,
                        'employer' => $contribution->contributor->supplied('employer'),
                        'occupation' => $contribution->contributor->supplied('occupation'),
                        'answerable' => $contribution->contributor->missingDisclosures() !== [],
                        'answers' => array_values($contribution->contributor->answers->map(fn (ContributorAnswer $answer): array => [
                            'id' => $answer->id,
                            'received_on' => $answer->received_on->format('Y-m-d'),
                            'declined' => $answer->declined,
                            'occupation' => $answer->occupation,
                            'employer' => $answer->employer,
                        ])->all()),
                        'retention' => $retention[$contribution->contributor_id],
                    ],
                ];
            })->values()->all(),
        ]);
    }

    /**
     * The recorded report that covers this contribution, when information it
     * lacked arrived after that report was filed, or null (D-125). It stays
     * once an amended one is recorded, and gains the day of each filed on the
     * first day information arrived or later (D-160).
     *
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded
     * @return array{report_type: string, filed_on: string, arrived_on: list<string>, amended_on: list<string>}|null
     */
    private function filedBeforeAnswer(Contribution $contribution, bool $itemized, array $filings, string $today): ?array
    {
        $receivedOn = $contribution->received_on->format('Y-m-d');
        $covering = RecordRetention::of(
            [$receivedOn],
            array_map(fn (ReportFiling $filing): array => $filing->retentionInput(), $filings),
            $today,
        )['covered_by'][0];
        $filing = $covering === null ? null : $filings[$covering];

        $arrivedOn = LateInformation::of(
            $receivedOn,
            $itemized,
            $filing?->filed_on->format('Y-m-d'),
            $contribution->contributor->suppliedSince($receivedOn),
        );

        return $filing === null || $arrivedOn === [] ? null : [
            'report_type' => $filing->report_type->value,
            'filed_on' => $filing->filed_on->format('Y-m-d'),
            'arrived_on' => $arrivedOn,
            'amended_on' => $filing->amendedSince($arrivedOn[0]),
        ];
    }

    /**
     * The day this contribution was last corrected, and the recorded reports
     * that cover a date it ever had and were filed before then, or null when
     * there are none (D-144). Each carries the day of every amended one filed
     * on the day of that correction or later, and none goes away (D-160).
     *
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded
     * @return array{corrected_on: string, reports: list<array{report_type: string, filed_on: string, amended_on: list<string>}>}|null
     */
    private function filedBeforeCorrection(Contribution $contribution, array $filings): ?array
    {
        $reports = $contribution->filedBeforeCorrection($filings);
        $last = $contribution->corrections->last();

        return $last === null || $reports === [] ? null : [
            'corrected_on' => $last->correctedOn(),
            'reports' => array_map(fn (ReportFiling $filing): array => [
                'report_type' => $filing->report_type->value,
                'filed_on' => $filing->filed_on->format('Y-m-d'),
                'amended_on' => $filing->amendedSince($last->correctedOn()),
            ], $reports),
        ];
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
