<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\User;

/**
 * Who may erase a contributor (D-119): an owner, by an explicit act.
 *
 * Registered on Contributor by `#[UsePolicy]` and filed with the module, for
 * ContributionPolicy's reason. **It answers who may act, not whether the
 * contributor may yet be erased**: that is App\Donations\RecordRetention's,
 * asked by the controller, so a contributor still kept is refused with the
 * day their records are kept through rather than with a bare 403.
 */
class ContributorPolicy
{
    /**
     * Erase a contributor, with every contribution, follow-up request and
     * answer.
     */
    public function delete(User $operator): bool
    {
        return $operator->can(Permission::EraseContributors->value);
    }
}
