<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Izin melihat harga "Sekarang" (Komponen Sekarang dan Bundle Sekarang).
     * Sengaja tidak dilekatkan ke role mana pun: untuk sementara hanya akun
     * tertentu yang boleh melihat harga naik, sisanya cukup melihat harga origin.
     * Siapa yang mendapat izin ini diatur lewat Kelola Roles.
     */
    private const SLUG = 'view-harga-sekarang';

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            [
                'name' => 'Lihat Harga Sekarang',
                'description' => 'Lihat Komponen Sekarang dan Bundle Sekarang (harga yang sudah dinaikkan)',
                'group' => 'Price List',
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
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
