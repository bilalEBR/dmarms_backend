<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('user.{userId}', function ($user, int $userId) {
    return (int) $user->id === $userId;
});

Broadcast::channel('plant.{plantId}.maintenance', function ($user, int $plantId) {
    if ((int) $user->plant_id === $plantId) {
        return true;
    }

    return $user->hasAnyRole(['Super Admin', 'Tenant Admin', 'Admin']);
});

