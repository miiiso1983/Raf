<?php

namespace App\Modules\Access\Database\Seeders;

use App\Modules\Access\Support\PermissionCatalog as C;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Seeds the permission catalog and system role templates. Idempotent: re-syncs system roles. */
class AccessSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['organization', C::ORG_PERMISSIONS], ['platform', C::PLATFORM_PERMISSIONS]] as [$scope, $perms]) {
            foreach ($perms as $key => [$module, $sensitive]) {
                DB::table('permissions')->updateOrInsert(['key' => $key], ['scope_type' => $scope, 'module' => $module, 'is_sensitive' => $sensitive]);
            }
        }
        $permIds = DB::table('permissions')->pluck('id', 'key');

        foreach ([['organization', C::ORG_ROLES, C::orgRolePermissions()], ['platform', C::PLATFORM_ROLES, C::platformRolePermissions()]] as [$scope, $roles, $map]) {
            foreach ($roles as [$key, $ar, $en]) {
                $roleId = DB::table('roles')->whereNull('organization_id')->where(['scope_type' => $scope, 'key' => $key])->value('id');
                if (! $roleId) {
                    $roleId = DB::table('roles')->insertGetId([
                        'ulid' => (string) Str::ulid(), 'organization_id' => null, 'scope_type' => $scope, 'key' => $key,
                        'name' => json_encode(['ar' => $ar, 'en' => $en], JSON_UNESCAPED_UNICODE), 'is_system' => true,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('role_permissions')->where('role_id', $roleId)->delete();
                DB::table('role_permissions')->insert(array_map(fn ($p) => ['role_id' => $roleId, 'permission_id' => $permIds[$p]], $map[$key]));
            }
        }
    }
}
