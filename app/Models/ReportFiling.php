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
use Illuminate\Support\Carbon;

/**
 * A report the campaign filed (D-116): its type, its close of books and its
 * filing date. It holds no person.
 *
 * Which contributions it covers, and so how long their records are kept, is
 * computed from every filing's close of books (App\Donations\RecordRetention),
 * never stored. Editing or deleting a filing is not offered: the record axis
 * records what happened. Nothing here is legal advice.
 *
 * @property int $id
 * @property ReportType $report_type
 * @property Carbon $close_of_books
 * @property Carbon $filed_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['report_type', 'close_of_books', 'filed_on'])]
#[UsePolicy(ReportFilingPolicy::class)]
class ReportFiling extends Model
{
    /** @use HasFactory<ReportFilingFactory> */
    use HasFactory;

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
