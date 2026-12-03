<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $table = 'products';

    protected $fillable = ['company_id', 'kode', 'nama', 'deskripsi', 'satuan', 'is_active', 'foto'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function details()
    {
        return $this->hasMany(ProductDetail::class, 'product_id')->orderBy('urutan');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Harga satuan bundle yang diisikan ke form Usulan / Penawaran Harga saat
     * bundle dipilih: jumlah harga tiap rincian (bila harga kosong, subtotal/qty),
     * masing-masing sudah dinaikkan ke harga Sekarang. Rumus penjumlahannya sama
     * dengan yang dipakai form-form itu sebelumnya; hanya harganya yang naik.
     * Butuh relasi `details` sudah dimuat.
     */
    public function hargaSatuanSekarang(): int
    {
        $unit = 0;
        foreach ($this->details as $d) {
            $harga = (int) ($d->harga ?? 0);
            if ($harga <= 0) {
                $qty = (float) ($d->qty ?? 1);
                $sub = (int) ($d->subtotal ?? 0);
                if ($sub > 0 && $qty > 0) {
                    $harga = (int) round($sub / $qty);
                }
            }
            $unit += Komponen::hargaSekarangDari($harga);
        }

        return $unit;
    }
}
