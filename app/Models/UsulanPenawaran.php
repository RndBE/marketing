<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UsulanPenawaran extends Model
{
    protected $table = 'usulan_penawaran';

    protected $fillable = [
        'company_id',
        'target_company_id',
        'target_user_id',
        'judul',
        'jenis_transaksi',
        'pic_id',
        'prospect_id',
        'deskripsi',
        'nilai_estimasi',
        'created_by',
        'status',
        'tanggapan',
        'ditanggapi_oleh',
        'tanggal_ditanggapi',
        'tanggal_dibutuhkan',
        'penawaran_id',
        'penawaran_status',
        'penawaran_tanggapan',
        'signature_name',
        'signature_position',
        'signature_city',
        'signature_date',
        'signature_path',
    ];

    protected $casts = [
        'nilai_estimasi' => 'integer',
        'tanggal_ditanggapi' => 'datetime',
        'tanggal_dibutuhkan' => 'date',
        'signature_date' => 'date',
    ];

    public function pic(): BelongsTo
    {
        return $this->belongsTo(Pic::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function targetCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'target_company_id');
    }

    public function sharedCompanies(): BelongsToMany
    {
        return $this->belongsToMany(
            Company::class,
            'usulan_penawaran_company_visibility',
            'usulan_penawaran_id',
            'company_id'
        )->withTimestamps();
    }

    public function scopeVisibleToCompany(Builder $query, ?int $companyId): Builder
    {
        if (! $companyId) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $nested) use ($companyId) {
            $nested->where('company_id', $companyId)
                ->orWhere('target_company_id', $companyId)
                ->orWhereNull('target_company_id');
        });
    }

    public function isVisibleToCompany(?int $companyId): bool
    {
        if (! $companyId) {
            return false;
        }

        return $this->target_company_id === null
            || (int) $this->company_id === (int) $companyId
            || (int) $this->target_company_id === (int) $companyId;
    }

    /** Izin untuk melihat semua permohonan masuk walau bukan penerimanya (diberikan lewat role). */
    public const IZIN_LIHAT_SEMUA = 'view-all-permohonan';

    public static function lihatSemuaPermohonan(?User $user): bool
    {
        return $user !== null && ($user->isSuperadmin() || $user->hasPermission(self::IZIN_LIHAT_SEMUA));
    }

    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /**
     * Permohonan masuk di perusahaan ini yang penerimanya orang lain.
     * Permohonan tanpa penerima (data lama) milik seluruh perusahaan tujuan.
     */
    public function scopeDitujukanKeOrangLain(Builder $query, User $user, ?int $companyId): Builder
    {
        $t = $this->getTable();

        return $query->where($t.'.target_company_id', $companyId)
            ->whereNotNull($t.'.target_user_id')
            ->where($t.'.target_user_id', '!=', $user->id);
    }

    /** Terlihat oleh perusahaan DAN oleh orang ini (penerima, pelihat-semua, atau pihak peminta). */
    public function scopeVisibleToUser(Builder $query, ?User $user, ?int $companyId): Builder
    {
        $query->visibleToCompany($companyId);

        if (! $user || self::lihatSemuaPermohonan($user)) {
            return $query;
        }

        $t = $this->getTable();

        return $query->where(function (Builder $nested) use ($t, $user, $companyId) {
            $nested->whereNull($t.'.target_company_id')
                ->orWhere($t.'.target_company_id', '!=', $companyId)
                ->orWhereNull($t.'.target_user_id')
                ->orWhere($t.'.target_user_id', $user->id);
        });
    }

    public function isDirectedToOtherUser(User $user, ?int $companyId): bool
    {
        return $this->target_user_id !== null
            && (int) $this->target_company_id === (int) $companyId
            && (int) $this->target_user_id !== (int) $user->id;
    }

    public function isVisibleToUser(?User $user, ?int $companyId): bool
    {
        if (! $this->isVisibleToCompany($companyId)) {
            return false;
        }

        return ! $user
            || self::lihatSemuaPermohonan($user)
            || ! $this->isDirectedToOtherUser($user, $companyId);
    }

    /** Sisi penjual: tanpa penerima siapa pun yang berizin boleh; dengan penerima hanya dia (admin cadangan). */
    public function canBeAnsweredBy(User $user): bool
    {
        return $this->target_user_id === null
            || $user->isSuperadmin()
            || (int) $this->target_user_id === (int) $user->id;
    }

    /**
     * Usulan bertarget perusahaan lain adalah Permohonan Harga: halaman dan
     * PDF-nya dikelola modul Penawaran Harga. Tanpa target perusahaan ia
     * usulan internal, dan penawarannya tetap dibuka lewat modul Penawaran.
     */
    public function belongsToPenawaranHarga(): bool
    {
        return $this->target_company_id !== null;
    }

    /**
     * Pembuat kadang menulis daftar barang sebagai teks bebas di keterangan, satu
     * barang per baris dengan jumlah di ujung baris, mis. "Modul Multiconverter (2)".
     * Mengembalikan baris-baris itu sebagai item [judul, qty]. Teks dianggap daftar
     * barang bila minimal separuh barisnya berakhiran jumlah "(n)"; paragraf biasa
     * mengembalikan array kosong supaya tetap tampil sebagai keterangan.
     *
     * @return array<int, array{judul: string, qty: float}>
     */
    public function itemsFromDeskripsi(): array
    {
        $lines = preg_split('/\R/', (string) $this->deskripsi, -1, PREG_SPLIT_NO_EMPTY);
        $lines = array_values(array_filter(array_map('trim', $lines), fn ($line) => $line !== ''));

        $items = [];
        $withQty = 0;
        foreach ($lines as $line) {
            if (preg_match('/^(.*\S)\s*\(\s*(\d+(?:[.,]\d+)?)\s*\)$/u', $line, $m)) {
                $qty = (float) str_replace(',', '.', $m[2]);
                if ($qty > 0) {
                    $items[] = ['judul' => $m[1], 'qty' => $qty];
                    $withQty++;

                    continue;
                }
            }

            $items[] = ['judul' => $line, 'qty' => 1.0];
        }

        return $withQty > 0 && $withQty * 2 >= count($lines) ? $items : [];
    }

    public function scopePenawaranHarga(Builder $query): Builder
    {
        return $query->whereNotNull($this->getTable().'.target_company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditanggapi_oleh');
    }

    public function penawaran(): BelongsTo
    {
        return $this->belongsTo(Penawaran::class);
    }

    public function prospect(): BelongsTo
    {
        return $this->belongsTo(Prospect::class, 'prospect_id');
    }

    public function purchaseOrder()
    {
        return $this->hasOne(PurchaseOrder::class, 'usulan_id');
    }

    public function isRequesterCompany(?int $companyId): bool
    {
        return $companyId !== null && (int) $this->company_id === (int) $companyId;
    }

    public function isSupplierCompany(?int $companyId): bool
    {
        return $companyId !== null && (int) $this->target_company_id === (int) $companyId;
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(UsulanAttachment::class, 'usulan_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(UsulanItem::class, 'usulan_id')->orderBy('urutan');
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'draft' => 'Draft',
            'menunggu' => 'Menunggu Tanggapan',
            'ditanggapi' => 'Sudah Ditanggapi',
            'disetujui' => 'Disetujui',
            'ditolak' => 'Ditolak',
            default => $this->status,
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match ($this->status) {
            'draft' => 'slate',
            'menunggu' => 'amber',
            'ditanggapi' => 'blue',
            'disetujui' => 'green',
            'ditolak' => 'red',
            default => 'slate',
        };
    }
}
