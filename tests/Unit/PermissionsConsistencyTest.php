<?php

namespace Tests\Unit;

use App\Http\Controllers\HelperController;
use App\Models\Permission;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PermissionsConsistencyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function helper_controller_permissions_match_database_permissions()
    {
        // Seed permissions from PermissionSeeder behavior
        foreach (HelperController::listPermission() as $resource => $actions) {
            foreach ($actions as $action) {
                $name = trim($action . ' ' . $resource);
                Permission::updateOrCreate([
                    'name' => $name,
                ], [
                    'name' => $name,
                    'guard_name' => 'web',
                ]);
            }
        }

        $defined = collect(HelperController::listPermission())->flatMap(function ($actions, $resource) {
            return collect($actions)->map(fn($a) => trim($a . ' ' . $resource));
        })->unique()->sort()->values()->all();

        // Kunci checklist akses (prefix "akses:", katalog config/access.php, 27 Nov) bukan permission lama
        // HelperController — dicek terpisah: setiap kunci di DB harus ada di katalog (atau sentinel "akses:__diatur").
        $allPermissions = Permission::pluck('name')->unique();
        $accessKeysInDb = $allPermissions->filter(fn ($n) => str_starts_with($n, Access::PREFIX))->values();
        $inDb = $allPermissions->reject(fn ($n) => str_starts_with($n, Access::PREFIX))->sort()->values()->all();

        $knownAccessKeys = collect(Access::allKeys())->map(fn ($k) => Access::PREFIX . $k)->push(Access::CONFIGURED)->all();
        $unknownAccessKeys = $accessKeysInDb->diff($knownAccessKeys)->all();
        $this->assertEmpty($unknownAccessKeys, 'Kunci akses di DB tidak ada di katalog config/access.php: ' . implode(', ', $unknownAccessKeys));

        // If there are differences, fail and show them
        $missingInDb = array_diff($defined, $inDb);
        $extraInDb = array_diff($inDb, $defined);

        $this->assertEmpty($missingInDb, 'Permissions defined in HelperController::listPermission() missing from DB: ' . implode(', ', $missingInDb));
        $this->assertEmpty($extraInDb, 'Permissions present in DB but not defined in HelperController::listPermission(): ' . implode(', ', $extraInDb));

        $this->assertEquals($defined, $inDb);
    }
}
