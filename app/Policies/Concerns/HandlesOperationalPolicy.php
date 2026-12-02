<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

trait HandlesOperationalPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Model $record): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->canEdit();
    }

    public function update(User $user, Model $record): bool
    {
        return $user->canEdit();
    }

    public function delete(User $user, Model $record): bool
    {
        return $user->isOwnerAdmin();
    }
}
