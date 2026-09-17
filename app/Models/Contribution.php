<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\ContributionPolicy;
use Database\Factories\ContributionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money a campaign received from one contributor (D-101).
 *
 * The amount is whole cents, so the itemization boundary is exact: $200.00 is
 * not over it and $200.01 is (App\Donations\Itemization). The date of receipt
 * decides the election cycle it is aggregated in (App\Donations\HouseElectionCycle).
 * It holds nothing about the person: everything that names them is on the
 * contributor. Election designation, refunds and how the money arrived are not
 * recorded in this slice (D-101, D-102).
 *
 * @property int $id
 * @property int $contributor_id
 * @property int $amount_cents
 * @property Carbon $received_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Contributor $contributor
 */
#[Fillable(['amount_cents', 'received_on'])]
#[UsePolicy(ContributionPolicy::class)]
class Contribution extends Model
{
    /** @use HasFactory<ContributionFactory> */
    use HasFactory;

    /**
     * The source this contribution is aggregated under.
     *
     * @return BelongsTo<Contributor, $this>
     */
    public function contributor(): BelongsTo
    {
        return $this->belongsTo(Contributor::class);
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
