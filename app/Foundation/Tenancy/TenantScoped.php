<?php

namespace App\Foundation\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Applies the current request's DataScope to all queries on the model.
 *
 * Safe to add to any model: models whose table lacks a tenant_id/plant_id
 * column simply receive no predicate. When no DataScope is bound (console,
 * queues, seeders) or the scope is global, queries are unconstrained.
 */
trait TenantScoped
{
    /**
     * Per-using-class cache of table column existence checks.
     *
     * @var array<string, bool>
     */
    protected static array $tenantScopedColumns = [];

    public static function bootTenantScoped(): void
    {
        static::addGlobalScope('tenant_scope', function (Builder $builder): void {
            if (! app()->bound(DataScope::class)) {
                return;
            }

            $scope = app(DataScope::class);

            if ($scope->isGlobal()) {
                return;
            }

            $table = $builder->getModel()->getTable();

            if ($scope->tenantId && self::tableHasColumn($table, 'tenant_id')) {
                $builder->where("{$table}.tenant_id", $scope->tenantId);
            }

            if ($scope->isPlant()) {
                $plantColumn = static::plantScopeColumn();

                if (self::tableHasColumn($table, $plantColumn)) {
                    $scope->plantId
                        ? $builder->where("{$table}.{$plantColumn}", $scope->plantId)
                        : $builder->whereRaw('0 = 1');
                }
            }
        });
    }

    /**
     * Column that identifies the owning plant. Models that *are* plants
     * override this to their primary key.
     */
    protected static function plantScopeColumn(): string
    {
        return 'plant_id';
    }

    protected static function tableHasColumn(string $table, string $column): bool
    {
        return static::$tenantScopedColumns["{$table}.{$column}"]
            ??= Schema::hasColumn($table, $column);
    }
}
