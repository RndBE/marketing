<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Harga Sekarang jadi data tersendiri, bukan lagi hitungan origin x 1,2.
     *
     * - `harga_sekarang` ditambahkan ke komponen dan product_details, diisi awal
     *   dengan origin x 1,2 (sama persis dengan angka yang tampil sebelumnya,
     *   karena harga x 1,2 tidak pernah berakhir di ,5).
     * - `harga` (origin) dibuat boleh kosong: komponen atau rincian bundle yang
     *   ditambahkan lewat halaman Sekarang tidak punya harga origin.
     */
    public function up(): void
    {
        Schema::table('komponen', function (Blueprint $table) {
            $table->bigInteger('harga')->nullable()->default(0)->change();
            $table->bigInteger('harga_sekarang')->nullable()->after('harga');
        });

        Schema::table('product_details', function (Blueprint $table) {
            $table->bigInteger('harga')->nullable()->default(0)->change();
            $table->bigInteger('harga_sekarang')->nullable()->after('harga');
        });

        DB::table('komponen')->update(['harga_sekarang' => DB::raw('ROUND(COALESCE(harga, 0) * 1.2)')]);
        DB::table('product_details')->update(['harga_sekarang' => DB::raw('ROUND(COALESCE(harga, 0) * 1.2)')]);

        DB::table('permissions')->where('slug', 'view-harga-sekarang')->update([
            'name' => 'Lihat & Kelola Harga Sekarang',
            'description' => 'Lihat, tambah, ubah, dan hapus Komponen Sekarang dan Bundle Sekarang',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('komponen')->whereNull('harga')->update(['harga' => 0]);
        DB::table('product_details')->whereNull('harga')->update(['harga' => 0]);

        Schema::table('komponen', function (Blueprint $table) {
            $table->dropColumn('harga_sekarang');
            $table->bigInteger('harga')->default(0)->change();
        });

        Schema::table('product_details', function (Blueprint $table) {
            $table->dropColumn('harga_sekarang');
            $table->bigInteger('harga')->default(0)->change();
        });

        DB::table('permissions')->where('slug', 'view-harga-sekarang')->update([
            'name' => 'Lihat Harga Sekarang',
            'description' => 'Lihat Komponen Sekarang dan Bundle Sekarang (harga yang sudah dinaikkan)',
            'updated_at' => now(),
        ]);
    }
};
