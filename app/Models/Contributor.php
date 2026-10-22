<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\ContributorPolicy;
use App\Donations\RecordedFilings;
use App\Donations\RecordRetention;
use Database\Factories\ContributorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The source of a contribution: an individual who gave the campaign money.
 *
 * **Not a supporter, and deliberately not linked to one (D-101).** A supporter
 * is somebody the campaign writes to, keyed by an email that cannot be null; a
 * contributor is somebody the campaign received money from, who may have no
 * email at all. So a person who is both exists twice, entered apart, and "the
 * same source" for the itemization aggregate is this row, the one an owner
 * picked when recording a contribution. Two rows for one person are aggregated
 * apart, which D-101 accepted as the slice's largest cost.
 *
 * It holds the disclosures fec.gov lists for an itemized contribution from an
 * individual (Individual contributions, read 2026-12-01). Name and mailing
 * address are required by the schema, because a committee keeps "Name and
 * address of source" for contributions "of any amount" (Recording receipts);
 * employer and occupation may be missing, because best efforts makes a missing
 * answer lawful. **What a donor supplies later is an answer, its own record
 * (D-123)**, and these columns stay as first recorded: ask supplied() for what
 * stands, never the column. **Erasing a supporter never reaches this row, and the database
 * refuses to delete a contributor who still has contributions (D-103)**: a
 * committee keeps these records "for three years from the filing date of the
 * report to which they relate". **The one way out is an erasure** (deferral 37):
 * once retention() says the three years have passed, an owner's act (D-119)
 * deletes the answers, the follow-up requests, the corrections, the
 * contributions and this row, in that order (D-118). Nothing here is legal advice.
 *
 * Like Supporter, it names no connection, so it lives in the campaign's own
 * database.
 *
 * @property int $id
 * @property string $name
 * @property string $mailing_address
 * @property string|null $employer
 * @property string|null $occupation
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Contribution> $contributions
 * @property-read Collection<int, ContributorAnswer> $answers
 */
#[Fillable(['name', 'mailing_address', 'employer', 'occupation'])]
#[UsePolicy(ContributorPolicy::class)]
class Contributor extends Model
{
    /** @use HasFactory<ContributorFactory> */
    use HasFactory;

    /**
     * The disclosures that may be missing, and so the only ones an answer can
     * supply (D-126).
     *
     * @var list<'occupation'|'employer'>
     */
    public const array DISCLOSURES = ['occupation', 'employer'];

    /**
     * Every contribution received from this source.
     *
     * @return HasMany<Contribution, $this>
     */
    public function contributions(): HasMany
    {
        return $this->hasMany(Contribution::class);
    }

    /**
     * What this contributor answered when asked, in the order it arrived, and
     * in the order it was recorded between answers of one day.
     *
     * @return HasMany<ContributorAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(ContributorAnswer::class)->orderBy('received_on')->orderBy('id');
    }

    /**
     * The disclosures this row was recorded without, whatever was answered
     * since.
     *
     * @return list<'occupation'|'employer'>
     */
    public function missingDisclosures(): array
    {
        return array_values(array_filter(self::DISCLOSURES, fn (string $field): bool => $this->getAttribute($field) === null));
    }

    /**
     * A disclosure as it stands: the one first recorded, else the latest
     * answer that gave it (D-123), else null. **With a day, only answers that
     * arrived before it count**, which is what was held when a contribution of
     * that day was received; the order of an answer and a contribution within
     * one day is not known, so the contribution is read as having lacked it.
     *
     * @param  'occupation'|'employer'  $field
     */
    public function supplied(string $field, ?string $before = null): ?string
    {
        $given = $this->getAttribute($field) ?? $this->answers
            ->last(fn (ContributorAnswer $answer): bool => $answer->getAttribute($field) !== null
                && ($before === null || $answer->received_on->format('Y-m-d') < $before))
            ?->getAttribute($field);

        return is_string($given) ? $given : null;
    }

    /**
     * The day the last missing disclosure first arrived, or null while one is
     * still missing or when none ever was. A later answer moves nothing.
     */
    public function completedOn(): ?string
    {
        $arrivals = [];

        foreach ($this->missingDisclosures() as $field) {
            $first = $this->answers->first(fn (ContributorAnswer $answer): bool => $answer->getAttribute($field) !== null);

            if ($first === null) {
                return null;
            }

            $arrivals[] = $first->received_on->format('Y-m-d');
        }

        return $arrivals === [] ? null : max($arrivals);
    }

    /**
     * The days an answer gave a disclosure that a contribution received on
     * this day lacked.
     *
     * @return list<string>
     */
    public function suppliedSince(string $receivedOn): array
    {
        $lacked = array_filter(self::DISCLOSURES, fn (string $field): bool => $this->supplied($field, $receivedOn) === null);

        return array_values($this->answers
            ->filter(fn (ContributorAnswer $answer): bool => $answer->received_on->format('Y-m-d') >= $receivedOn
                && array_filter($lacked, fn (string $field): bool => $answer->getAttribute($field) !== null) !== [])
            ->map(fn (ContributorAnswer $answer): string => $answer->received_on->format('Y-m-d'))
            ->all());
    }

    /**
     * The day this contributor's first contribution was received, or null when
     * none is recorded.
     */
    public function firstReceivedOn(): ?string
    {
        return $this->contributions->min(fn (Contribution $contribution): string => $contribution->received_on->format('Y-m-d'));
    }

    /**
     * App\Donations\RecordRetention read for every contribution of this
     * contributor against the campaign's recorded filings: the last day the
     * records are kept, the filing that sets it with the values that did,
     * whether they may now be erased, and whether a contribution no recorded
     * report covers is what keeps them.
     *
     * **Every date a contribution ever had is asked, not only the one that
     * stands** (D-142), and the longest answer wins: erasing too soon cannot
     * be repaired. `earlier_date` is the date since corrected that keeps the
     * records longer than the dates that stand would, and whether a recorded
     * report covers it; null when none does.
     *
     * **So is every list of filings that ever stood** (D-151), for the same
     * reason. `earlier_filing` is the filing since corrected that keeps the
     * records longer than the filings that stand would, with the values it
     * held, the day they were corrected, and whether every date was then
     * covered; null when none does. The lists are read from the one that
     * stands back, so the correction named is the one that made the
     * difference. **While something is uncovered there is no last day**, and
     * the day given is the one the filings that stand would set.
     *
     * **The three years run from the latest day a report was filed**, in every
     * one of those lists (D-156, D-159). `amended_on` is the day of the amended
     * report that sets the last day, and `kept_by` the filing it amends; null
     * when the filing date itself sets it.
     *
     * `amendment_unread` is whether a recorded report covers a corrected
     * contribution and was filed before the correction
     * (Contribution::filedBeforeCorrection()), so that an amended one may
     * follow. **No rule was found that says whether that starts the
     * three years again** (11 CFR 102.9(c), 104.14(b) and 104.18, and the FEC's
     * guide for congressional candidates, read 2026-12-28). The FEC's 2025
     * workshop paper for candidate committees suggests that it does: "Retain
     * each record for three years from the date of the report on which it was
     * last disclosed" (Basics for Beginners, page 31, read 2026-12-30). It is
     * course material and does not name amended reports. An amended report the
     * campaign recorded is counted all the same, because erasing too soon
     * cannot be repaired; one that is not recorded is not. `amended_since` is
     * the day of each that is recorded for such a report and was filed on the
     * day of the contribution's last correction or later (D-160), so the page
     * can say so either way.
     *
     * @param  string  $today  `Y-m-d`
     * @return array{kept_through: string|null, kept_by: array{report_type: string, close_of_books: string, filed_on: string}|null, amended_on: string|null, erasable: bool, uncovered: bool, earlier_date: array{received_on: string, covered: bool}|null, earlier_filing: array{report_type: string, close_of_books: string, filed_on: string, corrected_on: string, covered: bool}|null, amendment_unread: bool, amended_since: list<string>}
     */
    public function retention(RecordedFilings $recorded, string $today): array
    {
        $receivedOn = array_values($this->contributions->flatMap(fn (Contribution $contribution): array => $contribution->everyReceivedOn())->all());
        $rules = array_map(fn (array $list): array => RecordRetention::of($receivedOn, $list['filings'], $today), $recorded->lists);

        $uncovered = array_find_key($rules, fn (array $rule): bool => in_array(null, $rule['covered_by'], true));
        $longest = 0;

        if ($uncovered === null) {
            foreach ($rules as $index => $rule) {
                $longest = $rule['kept_through'] > $rules[$longest]['kept_through'] ? $index : $longest;
            }
        }

        $rule = $rules[$longest];
        $list = $recorded->lists[$longest]['filings'];
        $endedBy = $recorded->lists[$uncovered ?? $longest]['ended_by'];
        $keptBy = $rule['kept_by'] === null ? null : $list[$rule['kept_by']];

        // One entry for each report a corrected contribution names, empty when
        // no amended one since is recorded.
        $amendedSince = $this->contributions->flatMap(fn (Contribution $contribution): array => array_map(
            fn (ReportFiling $filing): array => $filing->amendedSince((string) $contribution->corrections->last()?->correctedOn()),
            $contribution->filedBeforeCorrection($recorded->filings),
        ));

        return [
            'kept_through' => $rule['kept_through'],
            'kept_by' => $keptBy === null ? null : [
                'report_type' => $recorded->filings[$rule['kept_by']]->report_type->value,
                'close_of_books' => $keptBy['close_of_books'],
                'filed_on' => $keptBy['filed_on'],
            ],
            'amended_on' => $keptBy !== null && $keptBy['amended_on'] > $keptBy['filed_on'] ? $keptBy['amended_on'] : null,
            'erasable' => $uncovered === null && $rule['erasable'],
            'uncovered' => $uncovered !== null,
            'earlier_date' => $this->earlierDateKeeping($receivedOn, $rule, $list, $today),
            'earlier_filing' => $endedBy === null ? null : [
                ...$endedBy['correction']->typed(),
                // Named as it stands, which is how the filings page names it.
                'report_type' => $endedBy['filing']->report_type->value,
                'corrected_on' => $endedBy['correction']->correctedOn(),
                'covered' => $uncovered === null,
            ],
            'amendment_unread' => $amendedSince->isNotEmpty(),
            'amended_since' => array_values($amendedSince->flatten()->unique()->sort()->all()),
        ];
    }

    /**
     * The last day these records are kept, or null while there is none,
     * because a list of filings that ever stood leaves a contribution
     * uncovered. retention() still gives a day then, the one the filings that
     * stand would set.
     *
     * @param  string  $today  `Y-m-d`
     */
    public function lastDayKept(RecordedFilings $recorded, string $today): ?string
    {
        $retention = $this->retention($recorded, $today);

        return $retention['uncovered'] ? null : $retention['kept_through'];
    }

    /**
     * How many contributors' last day of keeping differs between two lists of
     * filings: what the owner is told after a correction or an amended report
     * (D-152, D-162). One who had no last day, or has none now, is compared as
     * such.
     */
    public static function countMoved(RecordedFilings $before, RecordedFilings $now): int
    {
        $today = now()->format('Y-m-d');

        return self::query()->with('contributions.corrections')->get()
            ->filter(fn (Contributor $contributor): bool => $contributor->lastDayKept($before, $today) !== $contributor->lastDayKept($now, $today))
            ->count();
    }

    /**
     * The date since corrected that keeps the records longer than the dates
     * that stand would, the latest of them when several do.
     *
     * @param  list<string>  $receivedOn  every date the contributions ever had
     * @param  array{covered_by: list<int|null>, kept_through: string|null, kept_by: int|null, erasable: bool}  $rule  App\Donations\RecordRetention read for them
     * @param  list<array{close_of_books: string, filed_on: string, amended_on: string|null}>  $filings
     * @return array{received_on: string, covered: bool}|null
     */
    private function earlierDateKeeping(array $receivedOn, array $rule, array $filings, string $today): ?array
    {
        if ($this->contributions->every(fn (Contribution $contribution): bool => $contribution->corrections->isEmpty())) {
            return null;
        }

        $standing = RecordRetention::of(
            array_values($this->contributions->map(fn (Contribution $contribution): string => $contribution->received_on->format('Y-m-d'))->all()),
            $filings,
            $today,
        );

        // A contribution not yet covered keeps the records by itself.
        if (in_array(null, $standing['covered_by'], true)) {
            return null;
        }

        $uncovered = in_array(null, $rule['covered_by'], true);

        if (! $uncovered && $rule['kept_through'] === $standing['kept_through']) {
            return null;
        }

        // Never empty: were every one of these dates one that stands, the two
        // answers above would have agreed.
        $keeping = array_keys($rule['covered_by'], $uncovered ? null : $rule['kept_by'], true);

        return [
            'received_on' => (string) collect($keeping)->map(fn (int $index): string => $receivedOn[$index])->max(),
            'covered' => ! $uncovered,
        ];
    }
}
