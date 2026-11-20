<?php

namespace App\Mcp\Tools;

use App\Models\Company;
use App\Models\Penawaran;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Daftar penawaran di CRM dengan filter status, periode, sales, perusahaan, dan kata kunci; terbaru lebih dulu. Isi `id` untuk satu penawaran lengkap dengan item dan rinciannya. Pengguna tanpa izin lihat-semua hanya melihat penawarannya sendiri.')]
#[IsReadOnly]
class DaftarPenawaran extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('ID penawaran, mis. dari path halaman /penawaran/{id}.'),
            'q' => $schema->string()->description('Kata kunci: nomor dokumen, judul, atau instansi.'),
            'status' => $schema->string()->enum(['menunggu', 'disetujui', 'ditolak', 'goal']),
            'dari' => $schema->string()->format('date')->description('Tanggal penawaran mulai, YYYY-MM-DD.'),
            'sampai' => $schema->string()->format('date')->description('Tanggal penawaran sampai, YYYY-MM-DD.'),
            'sales' => $schema->string()->description('Nama sales pembuat.'),
            'perusahaan' => $schema->string()->description('Kode perusahaan penerbit (AS/ATC).'),
            'limit' => $schema->integer()->min(1)->max(30)->default(10),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:menunggu,disetujui,ditolak,goal'],
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date'],
            'sales' => ['nullable', 'string', 'max:100'],
            'perusahaan' => ['nullable', 'string', 'exists:companies,code'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $query = self::terlihat($request->user())
            ->with(['docNumber', 'company:id,code', 'approval:id,status', 'user:id,name', 'items.details']);

        if (! empty($data['id'])) {
            $penawaran = $query->find($data['id']);

            return $penawaran
                ? Response::structured(CariPenawaranSerupa::rinci($penawaran) + [
                    'sales' => $penawaran->user?->name,
                    'url' => route('penawaran.show', $penawaran, false),
                ])
                : Response::error('Penawaran tidak ditemukan, atau pengguna tidak punya akses ke penawaran itu.');
        }

        foreach (preg_split('/\s+/', trim($data['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $kata) {
            $like = "%{$kata}%";
            $query->where(fn ($q) => $q->where('judul', 'like', $like)
                ->orWhere('instansi_tujuan', 'like', $like)
                ->orWhereHas('docNumber', fn ($d) => $d->where('doc_no', 'like', $like)));
        }

        match ($data['status'] ?? null) {
            null => null,
            'goal' => $query->where('is_goal', true),
            default => $query->whereHas('approval', fn ($q) => $q->where('module', 'penawaran')->where('status', $data['status'])),
        };

        self::periode($query, $data['dari'] ?? null, $data['sampai'] ?? null);

        $query
            ->when($data['sales'] ?? null, fn ($q, $nama) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$nama}%")))
            ->when($data['perusahaan'] ?? null, fn ($q, $kode) => $q->where('company_id', Company::where('code', $kode)->value('id')));

        $jumlah = (clone $query)->count();
        $penawaran = $query->latest('id')->limit($data['limit'] ?? 10)->get();

        return Response::structured([
            'jumlah_cocok' => $jumlah,
            'penawaran' => $penawaran->map(fn (Penawaran $p) => [
                'id' => $p->id,
                'no_dokumen' => $p->docNumber?->doc_no,
                'tanggal' => ($p->tanggal_penawaran ?? $p->created_at)?->toDateString(),
                'perusahaan' => $p->company?->code,
                'sales' => $p->user?->name,
                'judul' => $p->judul,
                'instansi_tujuan' => $p->instansi_tujuan,
                'status_approval' => $p->approval?->status,
                'goal' => (bool) $p->is_goal,
                'total' => $p->calcGrandTotal(),
                'url' => route('penawaran.show', $p, false),
            ])->all(),
        ]);
    }

    public static function lihatSemua(User $user): bool
    {
        return $user->hasRole('admin') || $user->hasPermission('view-all-penawaran');
    }

    /**
     * Penawaran yang boleh dilihat lewat asisten. Tanpa izin lihat-semua hanya
     * miliknya sendiri -- lebih sempit dari web (yang juga memuat penawaran yang ia
     * setujui atau yang dibagikan ke perusahaannya), tidak pernah lebih luas.
     */
    public static function terlihat(User $user): Builder
    {
        return Penawaran::query()
            ->tampilDiDaftar()
            ->when(! self::lihatSemua($user), fn ($q) => $q->where('id_user', $user->id));
    }

    /** Saring berdasarkan tanggal penawaran (tanggal dibuat bila kosong). */
    public static function periode(Builder $query, ?string $dari, ?string $sampai): Builder
    {
        $tanggal = 'DATE(COALESCE(penawaran.tanggal_penawaran, penawaran.created_at))';

        return $query
            ->when($dari, fn ($q) => $q->whereRaw("{$tanggal} >= ?", [$dari]))
            ->when($sampai, fn ($q) => $q->whereRaw("{$tanggal} <= ?", [$sampai]));
    }
}
