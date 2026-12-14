<?php

namespace App\Policies;

use App\Models\Schedule;
use App\Models\User;

class SchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role?->name, ['superadmin', 'admin'], true);
    }

    public function create(User $user): bool
    {
        return $user->role?->name === 'superadmin';
    }

    public function update(User $user, Schedule $schedule): bool
    {
        return $user->role?->name === 'superadmin';
    }

    public function delete(User $user, Schedule $schedule): bool
    {
        return $user->role?->name === 'superadmin';
    }

    public function deleteAny(User $user): bool
    {
        return $user->role?->name === 'superadmin';
    }
}
