<?php

namespace App\Policies;

use App\Models\FawryMachine;
use App\Models\User;

class FawryMachinePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, FawryMachine $machine): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isOwnerAdmin();
    }

    public function update(User $user, FawryMachine $machine): bool
    {
        return $user->isOwnerAdmin();
    }

    public function delete(User $user, FawryMachine $machine): bool
    {
        return $user->isOwnerAdmin();
    }
}
