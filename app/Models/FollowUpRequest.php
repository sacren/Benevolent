<?php

declare(strict_types=1);

namespace App\Models;

use App\Donations\FollowUpMethod;
use App\Donations\FollowUpRequestPolicy;
use Database\Factories\FollowUpRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A best-efforts follow-up request the campaign made for one contribution
 * (D-113): recorded only, never sent by the product.
 *
 * Whether it met the rule is computed, not stored (App\Donations\BestEffortsFollowUp),
 * so a late request, or a mailed one without its envelope, is kept as it
 * happened and shown as not meeting it. **The memorandum is free text about a
 * real person**, and it cannot be erased while the contribution it belongs to
 * is kept, because a contributor cannot be (D-103, deferral 37). Nothing here
 * is legal advice.
 *
 * @property int $id
 * @property int $contribution_id
 * @property Carbon $requested_on
 * @property FollowUpMethod $method
 * @property bool|null $envelope_enclosed
 * @property string|null $memo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Contribution $contribution
 */
#[Fillable(['requested_on', 'method', 'envelope_enclosed', 'memo'])]
#[UsePolicy(FollowUpRequestPolicy::class)]
class FollowUpRequest extends Model
{
    /** @use HasFactory<FollowUpRequestFactory> */
    use HasFactory;

    /**
     * The contribution this request asked about.
     *
     * @return BelongsTo<Contribution, $this>
     */
    public function contribution(): BelongsTo
    {
        return $this->belongsTo(Contribution::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_on' => 'date',
            'method' => FollowUpMethod::class,
            'envelope_enclosed' => 'boolean',
        ];
    }
}
