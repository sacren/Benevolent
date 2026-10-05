<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Donations\RecordAnswerRequest;
use App\Models\Contributor;
use App\Models\ContributorAnswer;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recording what a donor answered when asked for a missing occupation or
 * employer (D-121): owners record, Staff do not.
 *
 * **Authority is asked of ContributorAnswerPolicy**, for
 * ContributionController's reason. **The contributor is bound from the route
 * in the campaign the Host header names**
 * (tests/Tenancy/CampaignContributorAnswerHttpIsolationTest.php). **No
 * AuditEvent is written** (D-127), so deferral 10 stays settled. Nothing here
 * is legal advice.
 */
class ContributorAnswerController extends Controller
{
    use AuthorizesRequests;

    /**
     * Show the form, naming the contributor, what they have not given and the
     * earliest day an answer can carry.
     */
    public function create(Contributor $contributor): Response
    {
        $this->authorize('create', ContributorAnswer::class);

        return Inertia::render('contributors/answers/Create', [
            'contributor' => [
                'id' => $contributor->id,
                'name' => $contributor->name,
                'missing' => $contributor->missingDisclosures(),
                'first_received_on' => $contributor->firstReceivedOn(),
            ],
        ]);
    }

    /**
     * Record the answer against the contributor.
     *
     * **The contributor row is locked first**, as the erasure locks it
     * (ContributorController), so an answer recorded while they are erased
     * either goes with them or finds no contributor. Without the lock the key
     * would refuse the insert, and the log would keep what the donor said.
     */
    public function store(RecordAnswerRequest $request, Contributor $contributor): RedirectResponse
    {
        $this->authorize('create', ContributorAnswer::class);

        DB::transaction(function () use ($request, $contributor): void {
            Contributor::query()->whereKey($contributor->id)->lockForUpdate()->firstOrFail()
                ->answers()->create($request->answer());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Answer recorded.')]);

        return to_route('contributions.index');
    }
}
