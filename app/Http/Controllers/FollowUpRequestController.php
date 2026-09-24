<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Donations\BestEffortsFollowUp;
use App\Donations\FollowUpMethod;
use App\Http\Requests\Donations\RecordFollowUpRequest;
use App\Models\Contribution;
use App\Models\FollowUpRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recording a best-efforts follow-up request made for a contribution (D-113):
 * recorded only, never sent. Owners record, Staff do not.
 *
 * **Authority is asked of FollowUpRequestPolicy**, for ContributionController's
 * reason. **The contribution is bound from the route in the campaign the Host
 * header names**, so an id another campaign also uses means this campaign's
 * row (tests/Tenancy/CampaignFollowUpHttpIsolationTest.php). **No AuditEvent
 * is written**, as for a contribution (D-101), so deferral 10 stays settled.
 * Nothing here is legal advice.
 */
class FollowUpRequestController extends Controller
{
    use AuthorizesRequests;

    /**
     * Show the form, naming the contribution and when its request is due.
     *
     * The due date comes from App\Donations\BestEffortsFollowUp, so the form
     * and the list cannot disagree about it.
     */
    public function create(Contribution $contribution): Response
    {
        $this->authorize('create', FollowUpRequest::class);

        $contribution->load('contributor');

        return Inertia::render('contributions/follow-ups/Create', [
            'contribution' => [
                'id' => $contribution->id,
                'amount_cents' => $contribution->amount_cents,
                'received_on' => $contribution->received_on->format('Y-m-d'),
                'contributor_name' => $contribution->contributor->name,
                // Null when the contribution owes none, which the form says
                // and the store refuses.
                'follow_up_due_by' => BestEffortsFollowUp::of(
                    $contribution->received_on->format('Y-m-d'),
                    $contribution->owesFollowUp(),
                    [],
                    now()->format('Y-m-d'),
                )['follow_up_due_by'],
            ],
            'methods' => array_map(fn (FollowUpMethod $method): string => $method->value, FollowUpMethod::cases()),
        ]);
    }

    /**
     * Record the request against the contribution.
     */
    public function store(RecordFollowUpRequest $request, Contribution $contribution): RedirectResponse
    {
        $this->authorize('create', FollowUpRequest::class);

        $contribution->followUpRequests()->create($request->followUpRequest());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Follow-up request recorded.')]);

        return to_route('contributions.index');
    }
}
