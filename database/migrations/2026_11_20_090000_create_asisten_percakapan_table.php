<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Izin dibuat lewat migration (deploy hanya menjalankan `migrate --force`) dan
     * sengaja tidak dilekatkan ke role mana pun: setiap percakapan memakai kuota API
     * berbayar, jadi siapa yang boleh memakainya diputuskan lewat Kelola Roles.
     */
    private const SLUG = 'use-asisten-ai';

    public function up(): void
    {
        Schema::create('asisten_percakapan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('judul');
            // Riwayat format /chat/completions (user, assistant + tool_calls, tool),
            // dikirim ulang ke router LLM di setiap langkah.
            $table->longText('pesan');
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });

        DB::table('permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            [
                'name' => 'Pakai Asisten AI',
                'description' => 'Panel chat AI untuk menyusun penawaran dan memantau CRM',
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

        Schema::dropIfExists('asisten_percakapan');
    }
};
