<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Izin "lihat semua permohonan harga". Permohonan harga yang ditujukan ke satu
     * orang hanya terlihat oleh penerimanya; pemegang izin ini tetap melihat semuanya
     * (hanya melihat, menanggapi tetap hak penerima).
     *
     * Dilekatkan ke role admin_project supaya perilaku yang sudah disepakati (admin
     * project melihat semua) langsung berlaku setelah deploy. Role lain bisa diberi
     * lewat Kelola Roles. Superadmin tidak perlu izin ini.
     */
    private const SLUG = 'view-all-permohonan';

    private const ROLE = 'admin_project';

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            [
                'name' => 'Lihat Semua Permohonan Harga',
                'description' => 'Lihat semua permohonan harga masuk walau tidak ditujukan ke dirinya (hanya melihat)',
                'group' => 'Usulan Penawaran',
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );

        $permissionId = DB::table('permissions')->where('slug', self::SLUG)->value('id');
        $roleId = DB::table('roles')->where('slug', self::ROLE)->value('id');

        if ($roleId !== null) {
            DB::table('permission_role')->updateOrInsert(
                ['role_id' => $roleId, 'permission_id' => $permissionId],
                ['updated_at' => now(), 'created_at' => now()],
            );
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('slug', self::SLUG)->value('id');

        if ($permissionId !== null) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
