<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Komponen extends Model
{
    protected $table = 'komponen';

    /**
     * Kenaikan untuk tampilan "Komponen Sekarang". Harga naik tidak disimpan di tabel:
     * selalu dihitung dari `harga` (Komponen Origin), jadi mengubah harga origin
     * otomatis mengubah harga naiknya juga.
     */
    public const PERSEN_NAIK = 20;

    protected $fillable = [
        'company_id',
        'kode',
        'nama',
        'spesifikasi',
        'satuan',
        'harga',
        'is_active',
        'foto',
    ];

    protected $casts = [
        'harga' => 'integer',
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /** Harga origin dinaikkan PERSEN_NAIK persen, dibulatkan ke rupiah terdekat. */
    public function hargaNaik(): int
    {
        return self::hargaSekarangDari((int) $this->harga);
    }

    /**
     * Aturan "harga sekarang" yang dipakai bersama Komponen Sekarang dan Bundle
     * Sekarang, supaya keduanya selalu naik dengan persen yang sama.
     */
    public static function hargaSekarangDari(int $hargaOrigin): int
    {
        return (int) round($hargaOrigin * (100 + self::PERSEN_NAIK) / 100);
    }
}
