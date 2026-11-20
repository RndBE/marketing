<?php

namespace App\Mcp\Tools;

use App\Models\Prospect;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Daftar prospek/lead dengan filter status, kata kunci, atau follow-up yang terlambat. Tanpa izin lihat-semua hanya prospek yang dibuat atau ditugaskan ke pengguna.')]
#[IsReadOnly]
class DaftarProspek extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Kata kunci: judul, instansi, atau produk.'),
            'status' => $schema->string()->enum(array_keys(Prospect::statusOptions())),
            'terlambat' => $schema->boolean()->description('Hanya prospek terbuka yang jadwal follow-up berikutnya sudah lewat.'),
            'limit' => $schema->integer()->min(1)->max(30)->default(10),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', array_keys(Prospect::statusOptions()))],
            'terlambat' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $user = $request->user();

        $query = Prospect::query()
            ->with(['assignedTo:id,name', 'creator:id,name', 'pic'])
            ->when(
                ! ($user->hasRole('admin') || $user->hasPermission('view-all-prospect')),
                fn ($q) => $q->where(fn ($own) => $own->where('created_by', $user->id)->orWhere('assigned_to', $user->id)),
            )
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status));

        foreach (preg_split('/\s+/', trim($data['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $kata) {
            $like = "%{$kata}%";
            $query->where(fn ($q) => $q->where('judul', 'like', $like)
                ->orWhere('instansi', 'like', $like)
                ->orWhere('produk', 'like', $like));
        }

        if (! empty($data['terlambat'])) {
            $query->whereNotIn('status', ['won', 'lost'])
                ->whereDate('next_follow_up_at', '<', today())
                ->orderBy('next_follow_up_at');
        } else {
            $query->latest('updated_at');
        }

        $jumlah = (clone $query)->count();

        return Response::structured([
            'jumlah_cocok' => $jumlah,
            'prospek' => $query->limit($data['limit'] ?? 10)->get()->map(fn (Prospect $p) => [
                'id' => $p->id,
                'judul' => $p->display_title,
                'instansi' => $p->display_instansi,
                'status' => $p->status_label,
                'potensi_nilai' => $p->potensi_nilai,
                'sales' => $p->assignedTo?->name ?? $p->creator?->name,
                'follow_up_terakhir' => $p->last_follow_up_at?->toDateString(),
                'follow_up_berikutnya' => $p->next_follow_up_at?->toDateString(),
                'url' => route('prospects.show', $p, false),
            ])->all(),
        ]);
    }
}
