<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\JsPlugin;
use App\Models\User;

/** The super administrator alone: a plugin runs in every user's browser, as that user. No role can be given it. */
class JsPluginPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(User $user, JsPlugin $plugin): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function update(User $user, JsPlugin $plugin): bool
    {
        return $user->isSuperAdmin();
    }

    public function delete(User $user, JsPlugin $plugin): bool
    {
        return $user->isSuperAdmin();
    }
}
