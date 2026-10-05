<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\User;

/**
 * Who may record a donor's answer (D-121): whoever may record contributions,
 * because an answer completes that record.
 *
 * Registered on ContributorAnswer by `#[UsePolicy]` and filed with the module,
 * for ContributionPolicy's reason. The answers are listed on the contributions
 * page, which ContributionPolicy's `viewAny` governs, so this policy answers
 * `create` alone, as FollowUpRequestPolicy does.
 */
class ContributorAnswerPolicy
{
    /**
     * Record what a donor answered.
     */
    public function create(User $operator): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }
}
