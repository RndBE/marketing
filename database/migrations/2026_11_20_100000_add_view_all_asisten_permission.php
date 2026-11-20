<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Izin membaca percakapan Asisten AI milik semua pengguna. Sengaja tidak
     * dilekatkan ke role mana pun: isinya pertanyaan pengguna dan data CRM yang
     * diambil atas namanya, jadi siapa yang boleh memantau diputuskan lewat Kelola Roles.
     */
    private const SLUG = 'view-all-asisten';

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            [
                'name' => 'Pantau Percakapan Asisten AI',
                'description' => 'Lihat percakapan Asisten AI milik semua pengguna (hanya baca)',
                'group' => 'Asisten AI',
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
