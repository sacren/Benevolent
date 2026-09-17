<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\User;

/**
 * Who may see and record the contributions a campaign received (D-101).
 *
 * Registered on Contribution by `#[UsePolicy]` and filed with the module rather
 * than at `App\Policies\ContributionPolicy`, where the framework's path guessing
 * would find it whether or not the attribute existed (Blueprint §5, D-5). Here,
 * deleting the attribute turns the Owner allows red.
 *
 * **Only the abilities a surface asks for.** A policy denies an ability it has
 * no method for exactly as it denies one it refused, so a surface needing a
 * third ability adds its method and its allow test in the same edit. There is
 * no `update` or `delete`: D-101 leaves editing and deleting a contribution out.
 */
class ContributionPolicy
{
    /**
     * See the contributions the campaign received, with their contributors.
     */
    public function viewAny(User $operator): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }

    /**
     * Record a contribution, from a contributor already recorded or a new one.
     */
    public function create(User $operator): bool
    {
        return $operator->can(Permission::RecordContributions->value);
    }
}
