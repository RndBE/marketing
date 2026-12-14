<?php

namespace App\Services;

use App\Models\UsulanPenawaran;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Siapa saja di sebuah perusahaan yang layak dikabari.
 *
 * Dipisah supaya seluruh modul memakai aturan yang sama: hanya orang yang
 * memang menangani modulnya, dan tidak pernah pelaku aksinya sendiri.
 */
class PenerimaNotifikasi
{
    /**
     * Kalau ternyata tak seorang pun di perusahaan itu punya izin yang diminta,
     * notifikasinya jangan sampai hilang -- jatuhkan ke seluruh user perusahaan.
     *
     * @return Collection<int, User>
     */
    public static function diPerusahaan(?int $companyId, string $permission, ?User $aktor = null): Collection
    {
        if (! $companyId) {
            return collect();
        }

        $users = User::query()
            ->aktif()
            ->where('company_id', $companyId)
            ->with('roles')
            ->get();

        $berhak = $users->filter(
            fn (User $user) => $user->isSuperadmin() || $user->hasPermission($permission)
        );

        return ($berhak->isNotEmpty() ? $berhak : $users)
            // Pelaku aksinya sudah tahu apa yang baru saja dia lakukan.
            ->reject(fn (User $user) => $aktor && (int) $user->id === (int) $aktor->id)
            ->values();
    }

    /**
     * Sisi penjual sebuah permohonan harga. Tanpa penerima khusus: seluruh
     * perusahaan tujuan yang berizin (seperti dulu). Dengan penerima: dia,
     * ditambah yang memang melihat semua permohonan (izin view-all-permohonan, admin).
     * Penerima yang sudah tidak ada, nonaktif, atau pindah perusahaan jatuh ke aturan lama.
     *
     * @return Collection<int, User>
     */
    public static function diPenjual(UsulanPenawaran $usulan, string $permission, ?User $aktor = null): Collection
    {
        $companyId = $usulan->target_company_id;

        if (! $usulan->target_user_id) {
            return self::diPerusahaan($companyId, $permission, $aktor);
        }

        $users = User::query()
            ->aktif()
            ->where('company_id', $companyId)
            ->with('roles')
            ->get();

        $berhak = $users->filter(
            fn (User $user) => (int) $user->id === (int) $usulan->target_user_id
                || UsulanPenawaran::lihatSemuaPermohonan($user)
        );

        if ($berhak->doesntContain(fn (User $user) => (int) $user->id === (int) $usulan->target_user_id)) {
            return self::diPerusahaan($companyId, $permission, $aktor);
        }

        return $berhak
            ->reject(fn (User $user) => $aktor && (int) $user->id === (int) $aktor->id)
            ->values();
    }
}
