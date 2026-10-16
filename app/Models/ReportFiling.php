<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\ReportFilingPolicy;
use App\Donations\ReportType;
use Database\Factories\ReportFilingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A report the campaign filed (D-116): its type, its close of books and its
 * filing date. It holds no person.
 *
 * Which contributions it covers, and so how long their records are kept, is
 * computed from every filing's close of books (App\Donations\RecordRetention),
 * never stored. Deleting a filing is not offered (D-154). Nothing here is legal
 * advice.
 *
 * **Its three values are the right ones, not necessarily the ones first
 * typed** (D-150): correct() is the only way to change any, and it keeps what
 * it replaced, so every rule and page reads these columns and none has to ask
 * what stands. How long donors' records are kept also asks the earlier values
 * (App\Donations\RecordedFilings, D-151). An update that goes around correct()
 * through this model is refused; one made through the query builder fires no
 * model event and is not.
 *
 * @property int $id
 * @property ReportType $report_type
 * @property Carbon $close_of_books
 * @property Carbon $filed_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ReportFilingCorrection> $corrections
 */
#[Fillable(['report_type', 'close_of_books', 'filed_on'])]
#[UsePolicy(ReportFilingPolicy::class)]
class ReportFiling extends Model
{
    /** @use HasFactory<ReportFilingFactory> */
    use HasFactory;

    /**
     * Whether correct() is what is saving this row.
     */
    private bool $correcting = false;

    /**
     * Refuse a change of any typed value that would lose the one it replaces.
     */
    protected static function booted(): void
    {
        static::updating(function (ReportFiling $filing): void {
            if (! $filing->correcting && $filing->isDirty(['report_type', 'close_of_books', 'filed_on'])) {
                throw new LogicException('A report filing\'s type, close of books and filing date change only through ReportFiling::correct(), which keeps the values it replaces.');
            }
        });
    }

    /**
     * The values this filing held before each correction, in the order they
     * were replaced: the first is what was first typed.
     *
     * @return HasMany<ReportFilingCorrection, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(ReportFilingCorrection::class)->orderBy('id');
    }

    /**
     * The three values an owner types, and so the three a correction may
     * change (D-149), as they stand.
     *
     * @return array{report_type: string, close_of_books: string, filed_on: string}
     */
    public function typed(): array
    {
        return ['report_type' => $this->report_type->value, ...$this->retentionInput()];
    }

    /**
     * Put the type, the close of books and the filing date right, keeping the
     * values they replace, and say whether anything changed (D-150).
     *
     * **The filing is read again under its own lock**, so of two owners
     * correcting at once the second keeps what the first wrote, and an erasure
     * that has read the filings (App\Http\Controllers\ContributorController)
     * finishes first: it holds them under a shared lock until it is done.
     */
    public function correct(ReportType $type, string $closeOfBooks, string $filedOn): bool
    {
        return DB::transaction(function () use ($type, $closeOfBooks, $filedOn): bool {
            $this->refreshForUpdate();

            $right = ['report_type' => $type->value, 'close_of_books' => $closeOfBooks, 'filed_on' => $filedOn];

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
     * This filing as it was before its last correction, never saved: what
     * App\Http\Controllers\ReportFilingCorrectionController compares with to
     * say whose last day of keeping a correction moved (D-152). It keeps that
     * correction, which App\Donations\RecordedFilings then undoes to no
     * effect.
     */
    public function beforeLastCorrection(): self
    {
        $before = clone $this;
        $before->fill($this->corrections->last()?->typed() ?? []);

        return $before;
    }

    /**
     * This filing as App\Donations\RecordRetention reads it, written once for a
     * contributor's retention and for the report that covers a contribution.
     *
     * @return array{close_of_books: string, filed_on: string}
     */
    public function retentionInput(): array
    {
        return [
            'close_of_books' => $this->close_of_books->format('Y-m-d'),
            'filed_on' => $this->filed_on->format('Y-m-d'),
        ];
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
