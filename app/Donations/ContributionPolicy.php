<?php

declare(strict_types=1);

namespace App\Donations;

use App\Authorization\Permission;
use App\Models\Contribution;
use App\Models\User;

/**
 * Who may see, record and correct the contributions a campaign received
 * (D-101, D-138).
 *
 * Registered on Contribution by `#[UsePolicy]` and filed with the module rather
 * than at `App\Policies\ContributionPolicy`, where the framework's path guessing
 * would find it whether or not the attribute existed (Blueprint §5, D-5). Here,
 * deleting the attribute turns the Owner allows red.
 *
 * **Only the abilities a surface asks for.** A policy denies an ability it has
 * no method for exactly as it denies one it refused, so a surface needing
 * another ability adds its method and its allow test in the same edit. There
 * is no `delete`: D-101 left deleting a contribution out, and D-138 left it
 * there.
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
     * Put right a contribution's amount or date of receipt (D-143). Whoever
     * may record one may correct one, theirs or another owner's: the
     * correction does not say who made it (D-145).
     */
    public function update(User $operator, Contribution $contribution): bool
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
