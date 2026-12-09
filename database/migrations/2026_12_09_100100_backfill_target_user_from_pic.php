<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Permohonan harga lama memakai PIC/Klien untuk menyebut orang di perusahaan
     * tujuan. Isi penerima ("Tertuju") dalam dua langkah:
     * 1. nama PIC cocok dengan satu pengguna perusahaan tujuan;
     * 2. sisanya yang sudah ditanggapi: pengguna perusahaan tujuan yang menanggapi.
     * Permohonan yang belum ditanggapi dan tak cocok dibiarkan tanpa penerima
     * (tetap terlihat seluruh perusahaan tujuan).
     */
    public function up(): void
    {
        // Huruf kecil, tanpa spasi/tanda baca, huruf kembar dilebur: "Zaini" = "Zainni".
        $normalisasi = fn (?string $nama) => preg_replace('/(.)\1+/u', '$1', preg_replace('/[^a-z]/', '', strtolower((string) $nama)));

        $penggunaPerPerusahaan = DB::table('users')
            ->whereNotNull('company_id')
            ->get(['id', 'name', 'company_id'])
            ->groupBy('company_id');

        DB::table('usulan_penawaran')
            ->join('pics', 'pics.id', '=', 'usulan_penawaran.pic_id')
            ->whereNotNull('usulan_penawaran.target_company_id')
            ->whereNull('usulan_penawaran.target_user_id')
            ->orderBy('usulan_penawaran.id')
            ->get(['usulan_penawaran.id', 'usulan_penawaran.target_company_id', 'pics.nama'])
            ->each(function ($row) use ($normalisasi, $penggunaPerPerusahaan) {
                $nama = $normalisasi($row->nama);

                if ($nama === '') {
                    return;
                }

                $cocok = ($penggunaPerPerusahaan[$row->target_company_id] ?? collect())
                    ->filter(fn ($user) => $normalisasi($user->name) === $nama);

                if ($cocok->count() === 1) {
                    DB::table('usulan_penawaran')->where('id', $row->id)->update(['target_user_id' => $cocok->first()->id]);
                }
            });

        DB::table('usulan_penawaran')
            ->join('users', 'users.id', '=', 'usulan_penawaran.ditanggapi_oleh')
            ->whereNotNull('usulan_penawaran.target_company_id')
            ->whereNull('usulan_penawaran.target_user_id')
            ->whereColumn('users.company_id', 'usulan_penawaran.target_company_id')
            ->orderBy('usulan_penawaran.id')
            ->pluck('usulan_penawaran.ditanggapi_oleh', 'usulan_penawaran.id')
            ->each(fn ($userId, $id) => DB::table('usulan_penawaran')->where('id', $id)->update(['target_user_id' => $userId]));
    }

    public function down(): void
    {
        // Tidak bisa dibedakan dari penerima yang dipilih manual; dibiarkan.
    }
};
