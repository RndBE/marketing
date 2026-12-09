<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penerima permohonan harga di perusahaan tujuan. Kosong = ditujukan ke
     * seluruh perusahaan tujuan (perilaku lama), jadi data lama tidak berubah.
     */
    public function up(): void
    {
        Schema::table('usulan_penawaran', function (Blueprint $table) {
            $table->foreignId('target_user_id')->nullable()->after('target_company_id')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('usulan_penawaran', function (Blueprint $table) {
            $table->dropConstrainedForeignId('target_user_id');
        });
    }
};
