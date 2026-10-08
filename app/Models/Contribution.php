<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\BestEffortsFollowUp;
use App\Donations\ContributionPolicy;
use App\Donations\Itemization;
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
     * This contribution as App\Donations\Itemization reads it, written once
     * for the list's election-cycle total and for owesFollowUp().
     *
     * @return array{id: int, contributor_id: int, amount_cents: int, received_on: string}
     */
    public function itemizationInput(): array
    {
        return [
            'id' => $this->id,
            'contributor_id' => $this->contributor_id,
            'amount_cents' => $this->amount_cents,
            'received_on' => $this->received_on->format('Y-m-d'),
        ];
    }

    /**
     * This contribution as App\Donations\CalendarYearRecordkeeping reads it,
     * with the disclosures as they stand now, an answer's included (D-123).
     * Its contributor and their answers must be loaded, or are loaded here.
     *
     * @return array{id: int, contributor_id: int, amount_cents: int, received_on: string, employer: string|null, occupation: string|null}
     */
    public function recordkeepingInput(): array
    {
        return [
            ...$this->itemizationInput(),
            'employer' => $this->contributor->supplied('employer'),
            'occupation' => $this->contributor->supplied('occupation'),
        ];
    }

    /**
     * Whether a best-efforts follow-up request is owed for this contribution:
     * its contributor's total for the House election cycle, this contribution
     * included, is over $200, and their occupation or employer was missing
     * when it was received (D-113, D-122).
     *
     * **When it was received, not now**: an answer that arrived later leaves
     * the follow-up owed, so its verdict and its requests keep reading as they
     * did (D-123). An answer that arrived before leaves nothing to ask for.
     *
     * **The one place that asks**, for followUp() below and the refusal alike. The window is the election cycle because the rule is "in
     * excess of $200 per calendar year (or per election cycle, in the case of
     * an authorized committee)" (11 CFR 104.7(b)(2), read 2026-12-25), and a
     * candidate's committee is an authorized committee. That total is
     * App\Donations\Itemization's. **It is not the calendar year** that decides
     * whether the records must identify a contribution
     * (App\Donations\CalendarYearRecordkeeping), so either can hold without
     * the other. Nothing here is legal advice.
     *
     * Read from the contributor's own contributions alone, which is enough
     * because the aggregate is keyed by the contributor row. The list loads
     * them and the answers with the contributor, so asking for every row runs
     * no query.
     */
    public function owesFollowUp(): bool
    {
        $receivedOn = $this->received_on->format('Y-m-d');

        if ($this->contributor->supplied('employer', $receivedOn) !== null && $this->contributor->supplied('occupation', $receivedOn) !== null) {
            return false;
        }

        return Itemization::of(array_values($this->contributor->contributions->map(
            fn (Contribution $contribution): array => $contribution->itemizationInput(),
        )->all()))[$this->id]['itemized'];
    }

    /**
     * Where this contribution's best-efforts follow-up stands on a day:
     * App\Donations\BestEffortsFollowUp asked with what is recorded for it.
     *
     * **Written once for every page that states it**, the contributions list,
     * the follow-up form and the dashboard, so none can feed the rule
     * differently. The requests are read in the order they are loaded, which
     * is the order `requests_meeting_the_rule` answers in.
     *
     * @param  string  $today  `Y-m-d`
     * @return array{follow_up_due_by: string|null, follow_up: 'not_owed'|'due'|'met'|'answered'|'missed', requests_meeting_the_rule: list<bool>}
     */
    public function followUp(string $today): array
    {
        return BestEffortsFollowUp::of(
            $this->received_on->format('Y-m-d'),
            $this->owesFollowUp(),
            array_values($this->followUpRequests->map(fn (FollowUpRequest $request): array => [
                'requested_on' => $request->requested_on->format('Y-m-d'),
                'method' => $request->method,
                'envelope_enclosed' => $request->envelope_enclosed,
            ])->all()),
            $today,
            $this->contributor->completedOn(),
        );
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
