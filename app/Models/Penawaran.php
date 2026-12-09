<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Penawaran extends Model
{
    protected $table = 'penawaran';

    protected $fillable = [
        'company_id',
        'id_pic',
        'id_user',
        'prospect_id',
        'doc_number_id',
        'approval_id',
        'judul',
        'catatan',
        'instansi_tujuan',
        'nama_pekerjaan',
        'lokasi_pekerjaan',
        'tanggal_penawaran',
        'date_created',
        'date_updated',
        'discount_enabled',
        'discount_type',
        'discount_value',
        'tax_enabled',
        'tax_rate',
        'is_goal',
        'goal_at',
    ];
    protected $casts = [
        'discount_enabled' => 'boolean',
        'tax_enabled' => 'boolean',
        'discount_value' => 'decimal:2',
        'tanggal_penawaran' => 'date',
        'tax_rate' => 'decimal:2',
        'is_goal' => 'boolean',
        'goal_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'id_user');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function sharedCompanies(): BelongsToMany
    {
        return $this->belongsToMany(
            Company::class,
            'penawaran_company_visibility',
            'penawaran_id',
            'company_id'
        )->withTimestamps();
    }

    public function scopeVisibleToCompany(Builder $query, ?int $companyId): Builder
    {
        if (!$companyId) {
            return $query;
        }

        return $query->where(function (Builder $nested) use ($companyId) {
            $nested->where($this->getTable() . '.company_id', $companyId)
                ->orWhereHas('sharedCompanies', fn(Builder $sharedQuery) => $sharedQuery->where('companies.id', $companyId));
        });
    }

    public function isVisibleToCompany(?int $companyId): bool
    {
        if (!$companyId) {
            return false;
        }

        if ((int) $this->company_id === (int) $companyId) {
            return true;
        }

        if ($this->relationLoaded('sharedCompanies')) {
            return $this->sharedCompanies->contains(fn($company) => (int) $company->id === (int) $companyId);
        }

        return $this->sharedCompanies()->where('companies.id', $companyId)->exists();
    }

    /** Sembunyikan penawaran dari permohonan harga yang ditujukan ke orang lain di perusahaan ini. */
    public function scopeTanpaPermohonanOrangLain(Builder $query, ?User $user, ?int $companyId): Builder
    {
        if (! $user || UsulanPenawaran::lihatSemuaPermohonan($user)) {
            return $query;
        }

        return $query->whereDoesntHave('usulan', fn (Builder $u) => $u->ditujukanKeOrangLain($user, $companyId));
    }

    public function isDirectedToOtherUser(User $user, ?int $companyId): bool
    {
        return ! UsulanPenawaran::lihatSemuaPermohonan($user)
            && (bool) $this->usulan?->isDirectedToOtherUser($user, $companyId);
    }

    public function pic()
    {
        return $this->belongsTo(Pic::class, 'id_pic');
    }

    public function docNumber()
    {
        return $this->belongsTo(DocNumber::class, 'doc_number_id');
    }

    public function pdfRouteKey(): string
    {
        $docNo = $this->docNumber?->doc_no;

        if (!$docNo) {
            return (string) $this->getKey();
        }

        return str_replace(['/', '\\'], '-', $docNo);
    }

    public function approval()
    {
        return $this->belongsTo(Approval::class, 'approval_id');
    }

    public function cover()
    {
        return $this->hasOne(PenawaranCover::class, 'penawaran_id');
    }

    public function validity()
    {
        return $this->hasOne(PenawaranValidity::class, 'penawaran_id');
    }

    public function items()
    {
        return $this->hasMany(PenawaranItem::class, 'penawaran_id')->orderBy('urutan');
    }

    public function terms()
    {
        return $this->hasMany(PenawaranTerm::class, 'penawaran_id')->orderBy('urutan')->orderBy('id');
    }

    /**
     * Keterangan dalam urutan baca: poin utama, lalu sub-poinnya tepat di bawahnya.
     * `terms()` mengurutkan semua baris berdasarkan urutan saja, sehingga sub-poin
     * bercampur dengan poin utama. Tiap baris diberi atribut `depth` (0 atau 1).
     *
     * @return \Illuminate\Support\Collection<int, PenawaranTerm>
     */
    public function orderedTerms()
    {
        $terms = $this->terms;
        $ids = $terms->pluck('id')->all();
        $byParent = $terms->groupBy(fn ($t) => $t->parent_id && in_array($t->parent_id, $ids, true) ? $t->parent_id : 0);

        $ordered = collect();
        foreach ($byParent->get(0, collect()) as $root) {
            $root->setAttribute('depth', 0);
            $ordered->push($root);
            foreach ($byParent->get($root->id, collect()) as $child) {
                $child->setAttribute('depth', 1);
                $ordered->push($child);
            }
        }

        return $ordered;
    }

    public function termRoots()
    {
        return $this->hasMany(PenawaranTerm::class, 'penawaran_id')->whereNull('parent_id')->orderBy('urutan')->orderBy('id');
    }


    public function signatures()
    {
        return $this->hasMany(PenawaranSignature::class, 'penawaran_id')->orderBy('urutan');
    }

    public function attachments()
    {
        return $this->hasMany(PenawaranAttachment::class, 'penawaran_id')->orderBy('urutan');
    }

    public function penghapusan()
    {
        return $this->hasMany(PenghapusanPenawaran::class);
    }

    public function usulan()
    {
        return $this->hasOne(UsulanPenawaran::class, 'penawaran_id');
    }

    /**
     * Penawaran yang muncul di Daftar Penawaran: bukan penawaran paperless dari
     * Permohonan Harga, dan tidak sedang/sudah dihapus lewat alur penghapusan.
     */
    public function scopeTampilDiDaftar(Builder $query): Builder
    {
        return $query
            ->whereDoesntHave('usulan', fn ($q) => $q->penawaranHarga())
            ->whereDoesntHave('approval', fn ($q) => $q->where('module', 'penghapusan')->orWhere('status', 'dihapus'));
    }

    public function prospect()
    {
        return $this->belongsTo(Prospect::class, 'prospect_id');
    }

    public function calcItemsSubtotal(): int
    {
        return (int) $this->items->sum(fn($item) => $item->calcSubtotal());
    }

    public function calcDiscountAmount(): int
    {
        if (!$this->discount_enabled) {
            return 0;
        }

        $subtotal = $this->calcItemsSubtotal();
        $value = (float) ($this->discount_value ?? 0);
        $discount = ($this->discount_type ?? 'percent') === 'percent'
            ? (int) round($subtotal * ($value / 100))
            : (int) round($value);

        return min($discount, $subtotal);
    }

    public function calcDppTotal(): int
    {
        return $this->calcItemsSubtotal() - $this->calcDiscountAmount();
    }

    public function calcTaxAmount(): int
    {
        if (!$this->tax_enabled) {
            return 0;
        }

        return (int) round($this->calcDppTotal() * ((float) ($this->tax_rate ?? 11) / 100));
    }

    public function calcGrandTotal(): int
    {
        return $this->calcDppTotal() + $this->calcTaxAmount();
    }

    /**
     * Syarat penawaran dalam bentuk baris keterangan, satu poin per baris. Dipakai
     * dokumen turunan -- mis. Purchase Order -- sebagai isian bawaan yang masih bisa
     * disunting pengajunya.
     *
     * @return array<int, string>
     */
    public function syaratDokumen(): array
    {
        $notes = [];

        foreach ($this->orderedTerms() as $term) {
            $notes[] = trim(($term->judul ? $term->judul . ': ' : '') . $term->isi);
        }

        if (!$this->tax_enabled) {
            $notes[] = 'Harga belum termasuk pajak.';
        }

        return array_values(array_filter($notes));
    }
}
