<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\ContributorAnswerPolicy;
use Database\Factories\ContributorAnswerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a donor answered when asked for a missing occupation or employer, and
 * the day it arrived (D-123): one field or both, or a refusal, which supplies
 * neither (D-124).
 *
 * The contributor's own columns stay as first recorded, so what stands is
 * asked of Contributor::supplied(), never read from a column. Editing or
 * deleting an answer is not offered: a mistyped one is put right by a later
 * one, and both are kept. **It names what a person does and for whom**, so it
 * goes with their contributor's erasure. Nothing here is legal advice.
 *
 * @property int $id
 * @property int $contributor_id
 * @property Carbon $received_on
 * @property bool $declined
 * @property string|null $occupation
 * @property string|null $employer
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Contributor $contributor
 */
#[Fillable(['received_on', 'declined', 'occupation', 'employer'])]
#[UsePolicy(ContributorAnswerPolicy::class)]
class ContributorAnswer extends Model
{
    /** @use HasFactory<ContributorAnswerFactory> */
    use HasFactory;

    /**
     * The person who answered.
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
            'received_on' => 'date',
            'declined' => 'boolean',
        ];
    }
}
