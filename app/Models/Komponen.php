<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Komponen extends Model
{
    protected $table = 'komponen';

    /**
     * Kenaikan bawaan untuk mengisi harga Sekarang secara otomatis: saat komponen
     * atau rincian bundle ditambahkan lewat halaman Origin, dan untuk baris lama
     * yang harga Sekarang-nya masih kosong. Harga Sekarang yang sudah tersimpan
     * tidak dihitung ulang.
     */
    public const PERSEN_NAIK = 20;

    protected $fillable = [
        'company_id',
        'kode',
        'nama',
        'spesifikasi',
        'satuan',
        'harga',
        'harga_sekarang',
        'is_active',
        'foto',
    ];

    protected $casts = [
        'harga' => 'integer',
        'harga_sekarang' => 'integer',
        'is_active' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Harga Sekarang yang dipakai halaman Sekarang dan dokumen baru: nilai yang
     * tersimpan, atau origin dinaikkan bila belum pernah diisi.
     */
    public function hargaSekarang(): int
    {
        return $this->harga_sekarang !== null
            ? (int) $this->harga_sekarang
            : self::hargaSekarangDari((int) ($this->harga ?? 0));
    }

    /** Origin dinaikkan PERSEN_NAIK persen, dibulatkan ke rupiah terdekat. */
    public static function hargaSekarangDari(int $hargaOrigin): int
    {
        return (int) round($hargaOrigin * (100 + self::PERSEN_NAIK) / 100);
    }
}
