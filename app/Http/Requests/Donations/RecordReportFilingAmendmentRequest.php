<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use App\Models\ReportFiling;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Recording that a report was filed again to amend it (D-156).
 *
 * **What cannot have happened is refused**: a day after today, or one before
 * the filing date that stands. The filing's own day is accepted. The same day
 * twice for one filing is refused by
 * App\Http\Controllers\ReportFilingAmendmentController, since only under the
 * filing's lock is it known which days are held.
 *
 * It holds no person, so a refused form leaves none in the session
 * (tests/Tenancy/CampaignReportFilingAmendmentFormTest.php). Authority is
 * asked by the controller, not here. Nothing here is legal advice.
 */
class RecordReportFilingAmendmentRequest extends FormRequest
{
    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        /** @var ReportFiling $filing */
        $filing = $this->route('filing');

        return [
            'filed_on' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.$filing->filed_on->format('Y-m-d')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'filed_on' => 'date filed again',
        ];
    }

    /**
     * The day the report was filed again, `Y-m-d`.
     */
    public function filedOn(): string
    {
        return (string) $this->validated('filed_on');
    }
}
