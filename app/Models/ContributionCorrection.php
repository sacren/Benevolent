<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ContributionCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The amount and the date of receipt a contribution held until an owner put
 * them right, and when (D-140).
 *
 * **It holds what was replaced, never what stands**, which is on the
 * contribution. Contribution::correct() is the only writer. It does not say
 * which owner made it (D-145), and it holds no person. Who may correct is
 * App\Donations\ContributionPolicy's `update`, asked of the contribution, so
 * this model has no policy of its own. Nothing here is legal advice.
 *
 * @property int $id
 * @property int $contribution_id
 * @property int $amount_cents
 * @property Carbon $received_on
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 * @property-read Contribution $contribution
 */
#[Fillable(['amount_cents', 'received_on'])]
class ContributionCorrection extends Model
{
    /** @use HasFactory<ContributionCorrectionFactory> */
    use HasFactory;

    /**
     * The contribution put right.
     *
     * @return BelongsTo<Contribution, $this>
     */
    public function contribution(): BelongsTo
    {
        return $this->belongsTo(Contribution::class);
    }

    /**
     * The day of the correction, a UTC day (D-144).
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
            'amount_cents' => 'integer',
            'received_on' => 'date',
        ];
    }
}
