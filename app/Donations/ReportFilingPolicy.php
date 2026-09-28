<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\User;

/**
 * Who may see and record the reports a campaign filed (D-116): whoever may
 * record contributions, because a filing is part of that record.
 *
 * Registered on ReportFiling by `#[UsePolicy]` and filed with the module, for
 * ContributionPolicy's reason. **Only the abilities a surface asks for**: there
 * is no `update` or `delete`, because editing or deleting a filing is not
 * offered.
 */
class ReportFilingPolicy
{
    /**
     * See the filings, each with the period it covers.
     */
    public function viewAny(User $operator): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }

    /**
     * Record a report the campaign filed.
     */
    public function create(User $operator): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }
}
