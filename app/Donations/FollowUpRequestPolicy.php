<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\User;

/**
 * Who may record a best-efforts follow-up request (D-113): whoever may record
 * contributions, because a request is part of that record.
 *
 * Registered on FollowUpRequest by `#[UsePolicy]` and filed with the module, for
 * ContributionPolicy's reason. **Only the ability a surface asks for**: the
 * requests are listed on the contributions page, which ContributionPolicy's
 * `viewAny` governs, so this policy answers `create` alone.
 */
class FollowUpRequestPolicy
{
    /**
     * Record a follow-up request made for a contribution.
     */
    public function create(User $operator): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }
}
