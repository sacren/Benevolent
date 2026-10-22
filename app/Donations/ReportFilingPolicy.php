<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\ReportFiling;
use App\Models\User;

/**
 * Who may see, record, correct and record as amended the reports a campaign
 * filed (D-116, D-149, D-156): whoever may record contributions, because a
 * filing is part of that record.
 *
 * Registered on ReportFiling by `#[UsePolicy]` and filed with the module, for
 * ContributionPolicy's reason. **Only the abilities a surface asks for**: there
 * is no `delete`, because deleting a filing is not offered (D-154).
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
     * Put right a filing's type, close of books or filing date (D-149).
     * Whoever may record one may correct one, theirs or another owner's: the
     * correction does not say who made it (D-145).
     */
    public function update(User $operator, ReportFiling $filing): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }

    /**
     * Record that a filing was filed again to amend it (D-156). Not `update`:
     * the filing's own values stay as they are.
     */
    public function amend(User $operator, ReportFiling $filing): bool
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
