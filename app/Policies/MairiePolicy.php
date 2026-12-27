<?php

namespace App\Policies;

use App\Models\Mairie;
use App\Models\User;

/**
 * Chaque action reflète directement la
 * permission du manifeste. L'invariant « aucun utilisateur rattaché » pour la suppression douce vit dans
 * le contrôleur ; le superadmin, lui, supprime la mairie avec toutes ses données (DataPurger).
 */
class MairiePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('mairies.view');
    }

    public function view(User $user, Mairie $mairie): bool
    {
        return $user->can('mairies.view');
    }

    public function create(User $user): bool
    {
        return $user->can('mairies.create');
    }

    public function update(User $user, Mairie $mairie): bool
    {
        return $user->can('mairies.update');
    }

    public function delete(User $user, Mairie $mairie): bool
    {
        return $user->can('mairies.delete');
    }
}
