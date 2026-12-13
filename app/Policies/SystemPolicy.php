<?php

namespace App\Policies;

use App\Models\System;
use App\Models\User;

/**
 * Catalogue des systèmes (vidéosurveillance, détection incendie…) : ses documents de référence
 * (fiches techniques, schémas types) sont lisibles par qui voit des chantiers, ajoutés par qui crée ou modifie les chantiers.
 */
class SystemPolicy
{
    public function view(User $user, System $system): bool
    {
        return $user->canAny(['sites.view', 'sites.view.own']);
    }

    public function update(User $user, System $system): bool
    {
        return $user->canAny(['sites.update', 'sites.create']);
    }

    public function delete(User $user, System $system): bool
    {
        return $user->can('sites.delete');
    }
}
