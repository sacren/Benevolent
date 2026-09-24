<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\CalendarYearRecordkeeping;
use App\Donations\ContributionPolicy;
use Database\Factories\ContributionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Money a campaign received from one contributor (D-101).
 *
 * The amount is whole cents, so the itemization boundary is exact: $200.00 is
 * not over it and $200.01 is (App\Donations\Itemization). The date of receipt
 * decides the election cycle it is aggregated in (App\Donations\HouseElectionCycle).
 * It holds nothing about the person: everything that names them is on the
 * contributor. Election designation, refunds and how the money arrived are not
 * recorded (D-101, D-102). The best-efforts follow-up requests made for it
 * are its own rows (D-113).
 *
 * @property int $id
 * @property int $contributor_id
 * @property int $amount_cents
 * @property Carbon $received_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Contributor $contributor
 * @property-read Collection<int, FollowUpRequest> $followUpRequests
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
     * The best-efforts follow-up requests made for this contribution.
     *
     * @return HasMany<FollowUpRequest, $this>
     */
    public function followUpRequests(): HasMany
    {
        return $this->hasMany(FollowUpRequest::class);
    }

    /**
     * This contribution as App\Donations\CalendarYearRecordkeeping reads it,
     * written once for the list and for the follow-up form. Its contributor
     * must be loaded, or it is loaded here.
     *
     * @return array{id: int, contributor_id: int, amount_cents: int, received_on: string, employer: string|null, occupation: string|null}
     */
    public function recordkeepingInput(): array
    {
        return [
            'id' => $this->id,
            'contributor_id' => $this->contributor_id,
            'amount_cents' => $this->amount_cents,
            'received_on' => $this->received_on->format('Y-m-d'),
            'employer' => $this->contributor->employer,
            'occupation' => $this->contributor->occupation,
        ];
    }

    /**
     * Whether a best-efforts follow-up request is owed for this contribution:
     * it must be identified by occupation and employer, and its contributor
     * lacks either (D-113).
     *
     * Read from the contributor's own contributions alone, which is enough
     * because the calendar-year aggregate is keyed by the contributor row.
     */
    public function owesFollowUp(): bool
    {
        $theirs = $this->contributor->contributions()->get()
            ->each(fn (Contribution $contribution) => $contribution->setRelation('contributor', $this->contributor));

        return CalendarYearRecordkeeping::of(array_values($theirs->map(
            fn (Contribution $contribution): array => $contribution->recordkeepingInput(),
        )->all()))[$this->id]['identification_incomplete'];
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
