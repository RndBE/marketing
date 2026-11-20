<?php

namespace App\Http\Controllers;

use App\Models\AsistenPercakapan;
use App\Models\User;
use App\Services\AsistenAi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AsistenController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            AsistenPercakapan::where('user_id', $request->user()->id)
                ->latest('updated_at')
                ->limit(20)
                ->get(['id', 'judul', 'updated_at'])
                ->map(fn (AsistenPercakapan $p) => ['id' => $p->id, 'judul' => $p->judul, 'waktu' => $p->updated_at->diffForHumans()]),
        );
    }

    public function show(Request $request, AsistenPercakapan $percakapan, AsistenAi $asisten): JsonResponse
    {
        $this->pastikanMilik($request, $percakapan);

        return $this->jawab($percakapan, $asisten);
    }

    public function pesan(Request $request, AsistenAi $asisten): JsonResponse
    {
        $data = $request->validate([
            'percakapan_id' => ['nullable', 'integer'],
            'pesan' => ['required', 'string', 'max:4000'],
            'halaman' => ['nullable', 'array'],
            'halaman.judul' => ['nullable', 'string', 'max:200'],
            'halaman.path' => ['nullable', 'string', 'max:300'],
        ]);

        $percakapan = empty($data['percakapan_id'])
            ? AsistenPercakapan::create([
                'user_id' => $request->user()->id,
                'judul' => Str::limit(Str::squish($data['pesan']), 60),
                'pesan' => [],
            ])
            : AsistenPercakapan::where('user_id', $request->user()->id)->findOrFail($data['percakapan_id']);

        $asisten->tambahPesan($percakapan, $data['pesan'], $data['halaman'] ?? null);

        return $this->jawab($percakapan, $asisten);
    }

    public function langkah(Request $request, AsistenPercakapan $percakapan, AsistenAi $asisten): JsonResponse|StreamedResponse
    {
        $this->pastikanMilik($request, $percakapan);

        if (blank(config('services.copilot.kunci'))) {
            return response()->json(['pesan' => 'Asisten AI belum aktif: COPILOT_KUNCI belum diisi di server.'], 503);
        }

        // Satu giliran model bisa makan puluhan detik, ditambah jeda coba ulang router.
        @set_time_limit(240);

        if (! str_contains((string) $request->header('Accept'), 'text/event-stream')) {
            $hasil = $asisten->langkah($percakapan, $request->user());

            return isset($hasil['galat'])
                ? response()->json(['pesan' => $hasil['galat']], 502)
                : $this->jawab($percakapan, $asisten, ['buka' => $hasil['buka'], 'catatan' => $hasil['catatan']]);
        }

        // Seperti /copilot/chat go-hidro: data: {"tahap"|"alat"|"html"} ... {"selesai"} | {"galat"} ... [DONE]
        return response()->stream(function () use ($request, $percakapan, $asisten) {
            $kirim = function (array $event) {
                echo 'data: '.json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();
            };

            $hasil = $asisten->langkah($percakapan, $request->user(), $kirim);

            $kirim(isset($hasil['galat'])
                ? ['galat' => $hasil['galat']]
                : ['selesai' => $this->isi($percakapan, $asisten) + ['buka' => $hasil['buka'], 'catatan' => $hasil['catatan']]]);

            echo "data: [DONE]\n\n";
            flush();
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            // nginx (Plesk) menahan respons sampai selesai tanpa header ini.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function setujui(Request $request, AsistenPercakapan $percakapan, AsistenAi $asisten): JsonResponse
    {
        $this->pastikanMilik($request, $percakapan);

        $asisten->setujui($percakapan, $request->user());

        return $this->jawab($percakapan, $asisten);
    }

    /** Semua percakapan semua pengguna, untuk pemegang izin view-all-asisten. Hanya baca. */
    public function pantau(Request $request, AsistenAi $asisten): View
    {
        $filter = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer'],
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date'],
        ]);

        $query = AsistenPercakapan::query()
            ->with('user:id,name,company_id', 'user.company:id,code')
            ->when($filter['q'] ?? null, fn ($q, $kata) => $q->where(fn ($w) => $w
                ->where('judul', 'like', "%{$kata}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$kata}%"))))
            ->when($filter['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filter['dari'] ?? null, fn ($q, $tanggal) => $q->whereDate('updated_at', '>=', $tanggal))
            ->when($filter['sampai'] ?? null, fn ($q, $tanggal) => $q->whereDate('updated_at', '<=', $tanggal));

        $jumlah = ['percakapan' => (clone $query)->count(), 'pengguna' => (clone $query)->distinct()->count('user_id')];
        $percakapan = $query->latest('updated_at')->paginate(20)->withQueryString();

        return view('asisten.pantau', [
            'percakapan' => $percakapan,
            'ringkas' => $percakapan->getCollection()->mapWithKeys(fn (AsistenPercakapan $p) => [$p->id => $asisten->ringkas($p)]),
            'jumlah' => $jumlah,
            'pengguna' => User::whereIn('id', AsistenPercakapan::query()->distinct()->pluck('user_id'))->orderBy('name')->get(['id', 'name']),
            'filter' => $filter,
        ]);
    }

    public function pantauLihat(AsistenPercakapan $percakapan, AsistenAi $asisten): View
    {
        return view('asisten.pantau-lihat', [
            'percakapan' => $percakapan->load('user.company'),
            'ringkas' => $asisten->ringkas($percakapan),
            'item' => $asisten->tampilan($percakapan),
        ]);
    }

    private function pastikanMilik(Request $request, AsistenPercakapan $percakapan): void
    {
        abort_unless((int) $percakapan->user_id === (int) $request->user()->id, 404);
    }

    private function jawab(AsistenPercakapan $percakapan, AsistenAi $asisten, array $tambahan = []): JsonResponse
    {
        return response()->json($this->isi($percakapan, $asisten) + $tambahan);
    }

    private function isi(AsistenPercakapan $percakapan, AsistenAi $asisten): array
    {
        return [
            'id' => $percakapan->id,
            'judul' => $percakapan->judul,
            'status' => $asisten->status($percakapan),
            'item' => $asisten->tampilan($percakapan),
        ];
    }
}
