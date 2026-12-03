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
        'subtotal',
    ];

    protected $casts = [
        'qty' => 'decimal:2',
        'harga' => 'integer',
        'subtotal' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** Harga satuan untuk tampilan Bundle Sekarang; tidak disimpan. */
    public function hargaSekarang(): int
    {
        return Komponen::hargaSekarangDari((int) ($this->harga ?? 0));
    }

    public function subtotalSekarang(): int
    {
        return (int) round((float) ($this->qty ?? 0) * $this->hargaSekarang());
    }
}
