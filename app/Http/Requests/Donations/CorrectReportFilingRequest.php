<?php

declare(strict_types=1);

namespace App\Http\Requests\Donations;

use Illuminate\Validation\Rules\Unique;

/**
 * Putting right a report filing's type, close of books or filing date (D-149).
 *
 * **The rules are RecordReportFilingRequest's own**, so a corrected value
 * passes exactly what a new one passes, but for one: the close of books this
 * filing holds is its own to keep, and only another filing's is refused. All
 * three are asked for, whichever was wrong, because the form shows them as they
 * stand. A correction that changes none is refused by
 * App\Http\Controllers\ReportFilingCorrectionController under the lock, since
 * only there is it known what stands.
 *
 * It holds no person, so a refused form leaves none in the session
 * (tests/Tenancy/CampaignReportFilingCorrectionFormTest.php). Authority is
 * asked by the controller, not here. Nothing here is legal advice.
 */
class CorrectReportFilingRequest extends RecordReportFilingRequest
{
    /**
     * Another filing's close of books, never the corrected one's own.
     */
    protected function closeOfBooksIsFree(): Unique
    {
        return parent::closeOfBooksIsFree()->ignore($this->route('filing'));
    }
}
