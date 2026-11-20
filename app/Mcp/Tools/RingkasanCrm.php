<?php

namespace App\Mcp\Tools;

use App\Models\Company;
use App\Models\LaporanPerjalananMarketing;
use App\Models\Penawaran;
use App\Models\Prospect;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Ringkasan CRM untuk satu periode: jumlah dan nilai penawaran per status approval, goal, kinerja per sales, kunjungan marketing, dan kondisi pipeline prospek saat ini. Untuk direksi/manajer. Bawaan: awal bulan ini s.d. hari ini.')]
#[IsReadOnly]
class RingkasanCrm extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'dari' => $schema->string()->format('date')->description('YYYY-MM-DD.'),
            'sampai' => $schema->string()->format('date')->description('YYYY-MM-DD.'),
            'perusahaan' => $schema->string()->description('Kode perusahaan (AS/ATC). Kosongkan untuk semua.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date'],
            'perusahaan' => ['nullable', 'string', 'exists:companies,code'],
        ]);

        $user = $request->user();

        if (! DaftarPenawaran::lihatSemua($user)) {
            return Response::error('Ringkasan CRM butuh izin lihat semua penawaran.');
        }

        // `?:`, bukan `??`: sebagian model mengisi parameter opsional dengan string kosong.
        $admin = $user->hasRole('admin');
        $dari = ($data['dari'] ?? null) ?: today()->startOfMonth()->toDateString();
        $sampai = ($data['sampai'] ?? null) ?: today()->toDateString();
        $kode = ($data['perusahaan'] ?? null) ?: null;
        $companyId = $kode ? Company::where('code', $kode)->value('id') : null;

        // ponytail: total dihitung di PHP dari item karena tidak disimpan di kolom;
        // ribuan penawaran per periode masih ringan, simpan total di tabel kalau mulai lambat.
        $penawaran = DaftarPenawaran::periode(DaftarPenawaran::terlihat($user), $dari, $sampai)
            ->with(['approval:id,status', 'user:id,name', 'items.details'])
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->get();

        $total = $penawaran->mapWithKeys(fn (Penawaran $p) => [$p->id => $p->calcGrandTotal()]);
        $nilai = fn (Collection $c) => $c->sum(fn (Penawaran $p) => $total[$p->id]);
        $goal = $penawaran->where('is_goal', true);

        $hasil = [
            'periode' => ['dari' => $dari, 'sampai' => $sampai],
            'perusahaan' => $kode ?? 'semua',
            'penawaran' => [
                'jumlah' => $penawaran->count(),
                'nilai' => $nilai($penawaran),
                'per_status_approval' => $penawaran
                    ->groupBy(fn (Penawaran $p) => $p->approval?->status ?? 'tanpa_approval')
                    ->map(fn (Collection $c) => ['jumlah' => $c->count(), 'nilai' => $nilai($c)]),
                'goal' => ['jumlah' => $goal->count(), 'nilai' => $nilai($goal)],
            ],
            'per_sales' => $penawaran
                ->groupBy(fn (Penawaran $p) => $p->user?->name ?? '(tanpa nama)')
                ->map(fn (Collection $c, string $nama) => [
                    'sales' => $nama,
                    'penawaran' => $c->count(),
                    'nilai' => $nilai($c),
                    'disetujui' => $c->filter(fn (Penawaran $p) => $p->approval?->status === 'disetujui')->count(),
                    'goal' => $c->where('is_goal', true)->count(),
                    'nilai_goal' => $nilai($c->where('is_goal', true)),
                ])
                ->sortByDesc('nilai')
                ->values(),
        ];

        if ($admin || $user->hasPermission('view-all-marketing-report')) {
            $kunjungan = LaporanPerjalananMarketing::query()
                ->with('creator:id,name')
                ->whereBetween('tanggal_pertemuan', [$dari, $sampai])
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->get(['id', 'created_by']);

            $hasil['kunjungan_marketing'] = [
                'jumlah' => $kunjungan->count(),
                'per_sales' => $kunjungan->countBy(fn ($k) => $k->creator?->name ?? '(tanpa nama)')->sortDesc(),
            ];
        }

        if ($admin || $user->hasPermission('view-all-prospect')) {
            $prospek = Prospect::query()->when($companyId, fn ($q) => $q->where('company_id', $companyId));
            $terbuka = (clone $prospek)->whereNotIn('status', ['won', 'lost']);

            $hasil['prospek'] = [
                'baru_di_periode' => (clone $prospek)->whereBetween('tanggal_lead', [$dari, $sampai])->count(),
                'saat_ini_per_status' => (clone $prospek)->selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status')
                    ->mapWithKeys(fn ($n, $status) => [Prospect::statusOptions()[$status] ?? $status => $n]),
                'pipeline_terbuka' => ['jumlah' => (clone $terbuka)->count(), 'potensi_nilai' => (int) (clone $terbuka)->sum('potensi_nilai')],
                'follow_up_terlambat' => (clone $terbuka)->whereDate('next_follow_up_at', '<', today())->count(),
            ];
        }

        return Response::structured($hasil);
    }
}
