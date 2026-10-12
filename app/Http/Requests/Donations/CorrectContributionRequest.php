<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Stringable;

/**
 * Putting right a contribution's amount or date of receipt (D-138).
 *
 * **The rules are RecordContributionRequest's own, for these two fields and no
 * others** (D-143), so a corrected value passes exactly what a new one passes.
 * Both are asked for, whichever was wrong, because the form shows both as they
 * stand. A correction that changes neither is refused by
 * App\Http\Controllers\ContributionCorrectionController under the lock, since
 * only there is it known what stands.
 *
 * It holds no person, so a refused form leaves none in the session
 * (tests/Tenancy/CampaignContributionCorrectionTest.php). Authority is asked
 * by the controller, not here. Nothing here is legal advice.
 */
class CorrectContributionRequest extends RecordContributionRequest
{
    /**
     * @return array<string, array<int, Closure|Stringable|ValidationRule|string>>
     */
    public function rules(): array
    {
        return Arr::only(parent::rules(), ['amount', 'received_on']);
    }
}
