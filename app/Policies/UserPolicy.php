<?php

namespace App\Policies;

use App\Enums\RoleName;
use App\Models\User;

/**
 * Plafond de rôle (D9, ARCHITECTURE §6) : au-delà de la permission, un acteur n'agit que sur un compte que son
 * rôle peut gérer. Utile même pour l'admin national, visible sur toute la liste (sauf les superadmins) mais qui
 * ne peut agir ni sur un autre admin national, ni sur un superadmin.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('users.view');
    }

    public function create(User $user): bool
    {
        return $user->can('users.create');
    }

    public function update(User $user, User $target): bool
    {
        return $user->can('users.update') && $this->canManage($user, $target);
    }

    public function delete(User $user, User $target): bool
    {
        return $user->can('users.delete') && $this->canManage($user, $target);
    }

    public function activate(User $user, User $target): bool
    {
        return $user->can('users.activate') && $this->canManage($user, $target);
    }

    public function resetPassword(User $user, User $target): bool
    {
        return $user->can('users.reset_password') && $this->canManage($user, $target);
    }

    public function revokeAccess(User $user, User $target): bool
    {
        return $user->can('users.revoke_access') && $this->canManage($user, $target);
    }

    private function canManage(User $user, User $target): bool
    {
        // Compte partagé verrouillé : seul le superadmin (Gate::before) y touche.
        if ($target->profile_locked) {
            return false;
        }

        if (! ($user->roleName()?->canManage($target->roleName() ?? RoleName::Superadmin) ?? false)) {
            return false;
        }

        // Le maire ne gère que les agents de sa propre mairie.
        return $user->roleName() !== RoleName::Maire || ($user->mairie_id !== null && $target->mairie_id === $user->mairie_id);
    }
}
