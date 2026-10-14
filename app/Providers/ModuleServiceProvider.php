<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;

class ModuleServiceProvider extends ServiceProvider
{
    /**
     * List of all 5 DMARMS Modules
     */
    protected array $modules = [
        'Auth',
        'Organization',
        'Asset',
        'Maintenance',
        'Inventory',
        'Analytics',
    ];

    public function boot(): void
    {
        foreach ($this->modules as $module) {
            $routePath = app_path("Modules/{$module}/Routes/api.php");

            if (file_exists($routePath)) {
                Route::middleware('api')
                    ->prefix('api/v1/' . strtolower($module))
                    ->group($routePath);
            }

            $migrationPath = app_path("Modules/{$module}/Database/Migrations");

            if (is_dir($migrationPath)) {
                $this->loadMigrationsFrom($migrationPath);
            }
        }
    }
}