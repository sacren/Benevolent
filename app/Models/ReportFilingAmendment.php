<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ReportFilingAmendmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A day on which a report already recorded was filed again to amend it
 * (D-156, D-158).
 *
 * **It is not a filing**: it has no close of books of its own, and the filing
 * it belongs to keeps the day it was first filed. ReportFiling::amend() is the
 * only writer, and one is neither corrected nor removed (D-161). The product
 * holds no report's contents, so it does not say what was amended. It does not
 * say which owner recorded it, as a correction does not (D-145), and it holds
 * no person. Nothing here is legal advice.
 *
 * @property int $id
 * @property int $report_filing_id
 * @property Carbon $filed_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ReportFiling $filing
 */
#[Fillable(['filed_on'])]
class ReportFilingAmendment extends Model
{
    /** @use HasFactory<ReportFilingAmendmentFactory> */
    use HasFactory;

    /**
     * The filing this one amends.
     *
     * @return BelongsTo<ReportFiling, $this>
     */
    public function filing(): BelongsTo
    {
        return $this->belongsTo(ReportFiling::class, 'report_filing_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'filed_on' => 'date',
        ];
    }
}
