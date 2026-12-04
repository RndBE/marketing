<?php

namespace App\Models;

use App\Support\Terbilang;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'doc_number_id',
        'user_id',
        'pic_id',
        'parent_id',
        'penawaran_id',
        'judul',
        'catatan',
        'payment_info',
        'tgl_invoice',
        'jatuh_tempo',
        'status',
        'subtotal',
        'tax_percent',
        'tax_amount',
        'discount_amount',
        'grand_total'
    ];

    protected $casts = [
        'tgl_invoice' => 'date',
        'jatuh_tempo' => 'date',
        'tax_percent' => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function docNumber(): BelongsTo
    {
        return $this->belongsTo(DocNumber::class);
    }

    public function penawaran(): BelongsTo
    {
        return $this->belongsTo(Penawaran::class);
    }

    public function pic()
    {
        return $this->belongsTo(Pic::class, 'pic_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('urutan');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Invoice::class, 'parent_id');
    }

    public function signature()
    {
        return $this->hasOne(InvoiceSignature::class);
    }

    public function terms()
    {
        return $this->hasMany(InvoiceTerm::class)->orderBy('urutan');
    }

    public function getTerbilangAttribute()
    {
        return Terbilang::rupiah((int) $this->grand_total);
    }

    /** Pecahan rupiah diabaikan, seperti sebelumnya. */
    public static function terbilang($nilai)
    {
        return Terbilang::kata((int) $nilai);
    }
}
