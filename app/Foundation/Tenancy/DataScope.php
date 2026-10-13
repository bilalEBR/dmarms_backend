<?php

namespace App\Foundation\Tenancy;

use Illuminate\Database\Eloquent\Model;

/**
 * Immutable per-request data scope for the authenticated user.
 *
 * - global : no tenant/plant predicate
 * - tenant : filter by tenant_id
 * - plant  : filter by tenant_id + plant_id
 */
class DataScope
{
    public const GLOBAL = 'global';
    public const TENANT = 'tenant';
    public const PLANT = 'plant';

    public function __construct(
        public readonly string $scope,
        public readonly ?int $tenantId = null,
        public readonly ?int $plantId = null,
    ) {
    }

    public static function forUser(?Model $user): self
    {
        if (! $user) {
            return new self(self::GLOBAL);
        }

        $roleName = method_exists($user, 'getRoleNames')
            ? $user->getRoleNames()->first()
            : null;

        $scope = config(
            'access.scopes.'.$roleName,
            config('access.default_scope', self::PLANT)
        );

        return new self(
            scope: $scope,
            tenantId: $roleName ? ($user->tenant_id ? (int) $user->tenant_id : null) : null,
            plantId: $roleName ? ($user->plant_id ? (int) $user->plant_id : null) : null,
        );
    }

    public function isGlobal(): bool
    {
        return $this->scope === self::GLOBAL;
    }

    public function isTenant(): bool
    {
        return $this->scope === self::TENANT;
    }

    public function isPlant(): bool
    {
        return $this->scope === self::PLANT;
    }
}
