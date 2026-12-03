<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductDetail extends Model
{
    protected $table = 'product_details';

    protected $fillable = [
        'product_id',
        'urutan',
        'nama',
        'spesifikasi',
        'qty',
        'satuan',
        'harga',
        'harga_sekarang',
        'subtotal',
    ];

    protected $casts = [
        'qty' => 'decimal:2',
        'harga' => 'integer',
        'harga_sekarang' => 'integer',
        'subtotal' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Harga satuan Sekarang: yang tersimpan, atau origin dinaikkan bila belum
     * pernah diisi. Dipakai Bundle Sekarang dan saat bundle masuk dokumen baru.
     */
    public function hargaSekarang(): int
    {
        return $this->harga_sekarang !== null
            ? (int) $this->harga_sekarang
            : Komponen::hargaSekarangDari((int) ($this->harga ?? 0));
    }

    /** Subtotal Sekarang tidak disimpan; selalu qty x harga Sekarang. */
    public function subtotalSekarang(): int
    {
        return (int) round((float) ($this->qty ?? 0) * $this->hargaSekarang());
    }
}
