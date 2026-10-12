<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Donations\CorrectContributionRequest;
use App\Models\Contribution;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Putting right a contribution that was typed wrong (D-138): its amount or its
 * date of receipt, and nothing else (D-143). Owners correct, Staff do not.
 *
 * **Authority is asked of ContributionPolicy's `update`**, for
 * ContributionController's reason. **The contribution is bound from the route
 * in the campaign the Host header names**
 * (tests/Tenancy/CampaignContributionCorrectionTest.php). **No AuditEvent is
 * written, and the correction does not say who made it** (D-145), so deferral
 * 10 stays settled. Nothing here is legal advice.
 */
class ContributionCorrectionController extends Controller
{
    use AuthorizesRequests;

    /**
     * Show the form, holding the contribution as it stands.
     */
    public function create(Contribution $contribution): Response
    {
        $this->authorize('update', $contribution);

        return Inertia::render('contributions/corrections/Create', [
            'contribution' => [
                'id' => $contribution->id,
                ...$contribution->typed(),
                'contributor_name' => $contribution->contributor->name,
            ],
        ]);
    }

    /**
     * Correct the contribution, keeping the values it held.
     */
    public function store(CorrectContributionRequest $request, Contribution $contribution): RedirectResponse
    {
        $this->authorize('update', $contribution);

        ['amount_cents' => $amountCents, 'received_on' => $receivedOn] = $request->contribution();

        if (! $contribution->correct($amountCents, $receivedOn)) {
            throw ValidationException::withMessages([
                'contribution' => __('This contribution already has that amount and that date received.'),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Contribution corrected.')]);

        return to_route('contributions.index');
    }
}
