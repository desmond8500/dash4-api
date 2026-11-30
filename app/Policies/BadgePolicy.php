<?php

namespace App\Policies;

use App\Models\Badge;
use App\Models\User;

/**
 * Badges : `badges.*` ; un badge lié à un projet suit en plus les droits du projet (le chef de projet
 * n'a que les siens). Un badge sans projet est visible de tous ceux qui ont `badges.view`.
 */
class BadgePolicy
{
    public function view(User $user, Badge $badge): bool
    {
        return $user->can('badges.view') && $this->project($user, $badge);
    }

    public function update(User $user, Badge $badge): bool
    {
        return $user->can('badges.update') && $this->project($user, $badge);
    }

    public function delete(User $user, Badge $badge): bool
    {
        return $user->can('badges.delete') && $this->project($user, $badge);
    }

    private function project(User $user, Badge $badge): bool
    {
        return ! $badge->project_id || ($badge->project && $user->can('view', $badge->project));
    }
}
