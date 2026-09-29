<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\ContributorPolicy;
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
 * answer lawful. **Erasing a supporter never reaches this row, and the database
 * refuses to delete a contributor who still has contributions (D-103)**: a
 * committee keeps these records "for three years from the filing date of the
 * report to which they relate". **The one way out is an erasure** (deferral 37):
 * once retention() says the three years have passed, an owner's act (D-119)
 * deletes the follow-up requests, the contributions and this row, in that
 * order (D-118). Nothing here is legal advice.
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
 */
#[Fillable(['name', 'mailing_address', 'employer', 'occupation'])]
#[UsePolicy(ContributorPolicy::class)]
class Contributor extends Model
{
    /** @use HasFactory<ContributorFactory> */
    use HasFactory;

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
     * App\Donations\RecordRetention read for every contribution of this
     * contributor against the campaign's recorded filings: the last day the
     * records are kept, the filing that sets it, whether they may now be
     * erased, and whether a contribution no recorded report covers is what
     * keeps them.
     *
     * @param  list<ReportFiling>  $filings  every filing the campaign recorded
     * @param  string  $today  `Y-m-d`
     * @return array{kept_through: string|null, kept_by: ReportFiling|null, erasable: bool, uncovered: bool}
     */
    public function retention(array $filings, string $today): array
    {
        $rule = RecordRetention::of(
            array_values($this->contributions->map(fn (Contribution $contribution): string => $contribution->received_on->format('Y-m-d'))->all()),
            array_map(fn (ReportFiling $filing): array => [
                'close_of_books' => $filing->close_of_books->format('Y-m-d'),
                'filed_on' => $filing->filed_on->format('Y-m-d'),
            ], $filings),
            $today,
        );

        return [
            'kept_through' => $rule['kept_through'],
            'kept_by' => $rule['kept_by'] === null ? null : $filings[$rule['kept_by']],
            'erasable' => $rule['erasable'],
            'uncovered' => in_array(null, $rule['covered_by'], true),
        ];
    }
}
