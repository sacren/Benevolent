<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\BestEffortsFollowUp;
use App\Donations\ContributionPolicy;
use App\Donations\FollowUpMethod;
use App\Donations\Itemization;
use App\Donations\RecordRetention;
use Database\Factories\ContributionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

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
 * **Its amount and date are the right ones, not necessarily the ones first
 * typed** (D-140): correct() is the only way to change either, and it keeps
 * what it replaced, so every rule and page reads these columns and none has to
 * ask what stands. An update that goes around it through this model is
 * refused; one made through the query builder fires no model event and is not.
 *
 * @property int $id
 * @property int $contributor_id
 * @property int $amount_cents
 * @property Carbon $received_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Contributor $contributor
 * @property-read Collection<int, FollowUpRequest> $followUpRequests
 * @property-read Collection<int, ContributionCorrection> $corrections
 */
#[Fillable(['amount_cents', 'received_on'])]
#[UsePolicy(ContributionPolicy::class)]
class Contribution extends Model
{
    /** @use HasFactory<ContributionFactory> */
    use HasFactory;

    /**
     * Whether correct() is what is saving this row.
     */
    private bool $correcting = false;

    /**
     * Refuse a change of amount or date that would lose the value it replaces.
     */
    protected static function booted(): void
    {
        static::updating(function (Contribution $contribution): void {
            if (! $contribution->correcting && $contribution->isDirty(['amount_cents', 'received_on'])) {
                throw new LogicException('A contribution\'s amount and date of receipt change only through Contribution::correct(), which keeps the values it replaces.');
            }
        });
    }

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
     * The values this contribution held before each correction, in the order
     * they were replaced: the first is what was first typed.
     *
     * @return HasMany<ContributionCorrection, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(ContributionCorrection::class)->orderBy('id');
    }

    /**
     * The two values an owner types, and so the two a correction may change
     * (D-143), as they stand.
     *
     * @return array{amount_cents: int, received_on: string}
     */
    public function typed(): array
    {
        return [
            'amount_cents' => $this->amount_cents,
            'received_on' => $this->received_on->format('Y-m-d'),
        ];
    }

    /**
     * Put the amount and the date of receipt right, keeping the values they
     * replace, and say whether anything changed (D-140).
     *
     * **The contributor row is locked first**, as the erasure locks it
     * (App\Http\Controllers\ContributorController), because a corrected date
     * can move how long their records are kept: an erasure either finishes and
     * leaves nothing to correct, or waits and reads the corrected date. The
     * contribution is then read again under the lock, so of two owners
     * correcting at once the second keeps what the first wrote.
     */
    public function correct(int $amountCents, string $receivedOn): bool
    {
        return DB::transaction(function () use ($amountCents, $receivedOn): bool {
            Contributor::query()->whereKey($this->contributor_id)->lockForUpdate()->firstOrFail();
            $this->refreshForUpdate();

            $right = ['amount_cents' => $amountCents, 'received_on' => $receivedOn];

            if ($this->typed() === $right) {
                return false;
            }

            $this->corrections()->create($this->typed());
            $this->unsetRelation('corrections');

            $this->correcting = true;

            try {
                $this->update($right);
            } finally {
                $this->correcting = false;
            }

            return true;
        });
    }

    /**
     * Every date of receipt this contribution ever had, the one that stands
     * first, once each.
     *
     * @return non-empty-list<string>
     */
    public function everyReceivedOn(): array
    {
        return array_values(array_unique([
            $this->received_on->format('Y-m-d'),
            ...$this->corrections->map(fn (ContributionCorrection $correction): string => $correction->received_on->format('Y-m-d'))->all(),
        ]));
    }

    /**
     * The recorded reports that cover a date this contribution ever had and
     * were filed before the day it was last corrected, in the order they were
     * filed (D-144). Empty for one never corrected.
     *
     * "The committee must file an amended report if it: Discovers that an
     * earlier report contained erroneous information"
     * (https://www.fec.gov/help-candidates-and-committees/filing-amendments/,
     * section "Amending reporting forms", read 2026-12-28). **The product
     * holds no report's contents**, so this says that a report covers the
     * date, never that it was wrong, nor that an amended one recorded beside
     * it put this right (D-160). A report filed on the day of the correction is
     * left out: which came first is not recorded.
     * Nothing here is legal advice.
     *
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded
     * @return list<ReportFiling>
     */
    public function filedBeforeCorrection(array $filings): array
    {
        $correctedOn = $this->corrections->last()?->correctedOn();

        if ($correctedOn === null) {
            return [];
        }

        $coveredBy = RecordRetention::of(
            $this->everyReceivedOn(),
            array_map(fn (ReportFiling $filing): array => $filing->retentionInput(), $filings),
            $correctedOn,
        )['covered_by'];

        return array_values(collect($coveredBy)
            ->reject(fn (?int $index): bool => $index === null)
            ->unique()
            ->map(fn (?int $index): ReportFiling => $filings[(int) $index])
            ->filter(fn (ReportFiling $filing): bool => $filing->filed_on->format('Y-m-d') < $correctedOn)
            ->sortBy(fn (ReportFiling $filing): string => $filing->filed_on->format('Y-m-d'))
            ->all());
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
            ...$this->typed(),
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
        return $this->owedFollowUpAs($this->typed());
    }

    /**
     * owesFollowUp(), with these values in the place of this contribution's
     * own and the contributor's other contributions as they stand.
     *
     * @param  array{amount_cents: int, received_on: string}  $typed
     */
    private function owedFollowUpAs(array $typed): bool
    {
        $receivedOn = $typed['received_on'];

        if ($this->contributor->supplied('employer', $receivedOn) !== null && $this->contributor->supplied('occupation', $receivedOn) !== null) {
            return false;
        }

        return Itemization::of(array_values($this->contributor->contributions->map(
            fn (Contribution $contribution): array => $contribution->id === $this->id
                ? [...$contribution->itemizationInput(), ...$typed]
                : $contribution->itemizationInput(),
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
            $this->followUpInput(),
            $today,
            $this->contributor->completedOn(),
        );
    }

    /**
     * Where the follow-up stood with the values first typed, read on the day
     * they were first corrected, or null for a contribution never corrected
     * (D-141).
     *
     * **Read on that day and not on today's**, with only what was dated by
     * then: $250 put right to $25 stops owing a request, and one nobody then
     * made must not turn `missed` weeks later. **Not a full picture of the
     * past**: the contributor's other contributions are read as they stand
     * now, their own corrections included.
     *
     * @return array{follow_up: 'not_owed'|'due'|'met'|'answered'|'missed', read_on: string}|null
     */
    public function firstTypedFollowUp(): ?array
    {
        $first = $this->corrections->first();

        if ($first === null) {
            return null;
        }

        $typed = ['amount_cents' => $first->amount_cents, 'received_on' => $first->received_on->format('Y-m-d')];
        $readOn = $first->correctedOn();
        $completedOn = $this->contributor->completedOn();

        return [
            'follow_up' => BestEffortsFollowUp::of(
                $typed['received_on'],
                $this->owedFollowUpAs($typed),
                array_values(array_filter($this->followUpInput(), fn (array $request): bool => $request['requested_on'] <= $readOn)),
                $readOn,
                $completedOn !== null && $completedOn <= $readOn ? $completedOn : null,
            )['follow_up'],
            'read_on' => $readOn,
        ];
    }

    /**
     * The requests recorded, as App\Donations\BestEffortsFollowUp reads them.
     *
     * @return list<array{requested_on: string, method: FollowUpMethod, envelope_enclosed: bool|null}>
     */
    private function followUpInput(): array
    {
        return array_values($this->followUpRequests->map(fn (FollowUpRequest $request): array => [
            'requested_on' => $request->requested_on->format('Y-m-d'),
            'method' => $request->method,
            'envelope_enclosed' => $request->envelope_enclosed,
        ])->all());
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
