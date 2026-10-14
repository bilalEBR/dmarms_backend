<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\Organization\Database\Seeders\OrganizationDatabaseSeeder;
use App\Modules\Auth\Database\Seeders\AuthDatabaseSeeder;
use App\Modules\Asset\Database\Seeders\AssetDatabaseSeeder;
use App\Modules\Inventory\Database\Seeders\InventoryDatabaseSeeder;
use App\Modules\Maintenance\Database\Seeders\MaintenanceDatabaseSeeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            OrganizationDatabaseSeeder::class,
            AuthDatabaseSeeder::class,
            AssetDatabaseSeeder::class,  
            InventoryDatabaseSeeder::class,
            MaintenanceDatabaseSeeder::class 
        ]);
    }
}