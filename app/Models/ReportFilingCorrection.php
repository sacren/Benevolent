<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\ReportType;
use Database\Factories\ReportFilingCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The type, the close of books and the filing date a report filing held until
 * an owner put them right, and when (D-150).
 *
 * **It holds what was replaced, never what stands**, which is on the filing.
 * ReportFiling::correct() is the only writer. It does not say which owner made
 * it, as a contribution's does not (D-145), and it holds no person. Nothing
 * here is legal advice.
 *
 * @property int $id
 * @property int $report_filing_id
 * @property ReportType $report_type
 * @property Carbon $close_of_books
 * @property Carbon $filed_on
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 * @property-read ReportFiling $filing
 */
#[Fillable(['report_type', 'close_of_books', 'filed_on'])]
class ReportFilingCorrection extends Model
{
    /** @use HasFactory<ReportFilingCorrectionFactory> */
    use HasFactory;

    /**
     * The filing put right.
     *
     * @return BelongsTo<ReportFiling, $this>
     */
    public function filing(): BelongsTo
    {
        return $this->belongsTo(ReportFiling::class, 'report_filing_id');
    }

    /**
     * The three values replaced, as ReportFiling::typed() gives those that
     * stand.
     *
     * @return array{report_type: string, close_of_books: string, filed_on: string}
     */
    public function typed(): array
    {
        return [
            'report_type' => $this->report_type->value,
            'close_of_books' => $this->close_of_books->format('Y-m-d'),
            'filed_on' => $this->filed_on->format('Y-m-d'),
        ];
    }

    /**
     * The day of the correction, a UTC day, as a contribution's is (D-144).
     */
    public function correctedOn(): string
    {
        return $this->created_at->format('Y-m-d');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'report_type' => ReportType::class,
            'close_of_books' => 'date',
            'filed_on' => 'date',
        ];
    }
}
