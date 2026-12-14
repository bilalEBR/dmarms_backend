<?php

use App\Modules\Organization\Models\Plant;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('user.{userId}', function ($user, int $userId) {
    return (int) $user->id === $userId;
});

Broadcast::channel('plant.{plantId}.maintenance', function ($user, int $plantId) {
    if ((int) $user->plant_id === $plantId) {
        return true;
    }

    if ($user->hasRole('Super Admin')) {
        return true;
    }

    if ($user->hasAnyRole(['Tenant Admin', 'Admin'])) {
        return Plant::query()
            ->where('id', $plantId)
            ->where('tenant_id', $user->tenant_id)
            ->exists();
    }

    return false;
});

Broadcast::channel('plant.{plantId}.inventory', function ($user, int $plantId) {
    if ((int) $user->plant_id === $plantId) {
        return true;
    }

    if ($user->hasRole('Super Admin')) {
        return true;
    }

    if ($user->hasAnyRole(['Company Manager', 'Tenant Admin', 'Admin'])) {
        return Plant::query()
            ->where('id', $plantId)
            ->where('tenant_id', $user->tenant_id)
            ->exists();
    }

    return false;
});

Broadcast::channel('tenant.{tenantId}.inventory', function ($user, int $tenantId) {
    if ($user->hasRole('Super Admin')) {
        return true;
    }

    return (int) $user->tenant_id === $tenantId;
});

