<?php

namespace App\Http\Controllers;

use App\Models\Komponen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Komponen punya dua harga yang berdiri sendiri:
 *   - Origin   (`harga`)          : dikelola di Komponen Origin, sebagai pembanding.
 *   - Sekarang (`harga_sekarang`) : dikelola di Komponen Sekarang, dipakai dokumen baru.
 * Data lain (kode, nama, spesifikasi, satuan, foto, status) milik bersama, jadi
 * mengubahnya di satu halaman ikut terlihat di halaman lain.
 * Komponen tanpa harga origin tidak tampil di Komponen Origin. Hapus di Origin
 * hanya mengosongkan harga origin (komponen tetap ada di Sekarang); hapus di
 * Sekarang menghapus komponen dari keduanya.
 * Form di kedua halaman mengirim harga lewat field `harga`; kolom tujuannya
 * ditentukan oleh halaman (mode).
 */
class KomponenController extends Controller
{
    private const KOLOM_HARGA = ['origin' => 'harga', 'sekarang' => 'harga_sekarang'];

    private const HALAMAN = ['origin' => 'komponen.index', 'sekarang' => 'komponen.sekarang'];

    public function index(Request $request)
    {
        return $this->daftar($request, 'origin');
    }

    public function sekarang(Request $request)
    {
        return $this->daftar($request, 'sekarang');
    }

    private function daftar(Request $request, string $mode)
    {
        $q = trim((string) $request->query('q', ''));
        $perPage = (int) $request->query('per_page', 20);
        if (!in_array($perPage, [10, 15, 25, 50, 100]))
            $perPage = 20;

        $komponen = Komponen::query()
            ->with('company:id,name,code')
            ->where('is_active', true)
            ->when($mode === 'origin', fn ($query) => $query->whereNotNull('harga'))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($nested) use ($q) {
                    $nested->where('nama', 'like', "%{$q}%")
                        ->orWhere('kode', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return view('komponen.index', compact('komponen', 'q', 'perPage', 'mode'));
    }

    public function store(Request $request)
    {
        return $this->simpanBaru($request, 'origin');
    }

    public function storeSekarang(Request $request)
    {
        return $this->simpanBaru($request, 'sekarang');
    }

    private function simpanBaru(Request $request, string $mode)
    {
        $companyId = (int) $this->currentCompanyId($request->user());

        // Di Origin, kode milik komponen yang sudah dihapus dari Origin (harga
        // origin kosong) boleh dipakai lagi: komponen itu dikembalikan ke Origin.
        $kodeUnik = Rule::unique('komponen', 'kode')->where('company_id', $companyId);
        if ($mode === 'origin') {
            $kodeUnik->whereNotNull('harga');
        }

        $payload = $request->validate([
            'kode' => ['nullable', 'string', 'max:50', $kodeUnik],
            'nama' => 'required|string|max:255',
            'spesifikasi' => 'nullable|string',
            'satuan' => 'nullable|string|max:50',
            'harga' => 'required|integer|min:0',
            'foto' => 'nullable|image|max:2048',
        ]);

        $fotoPath = null;
        if ($request->hasFile('foto')) {
            $fotoPath = $request->file('foto')->store('komponen', 'public');
        }

        $harga = (int) $payload['harga'];
        unset($payload['harga'], $payload['foto']);

        $tersembunyi = $mode === 'origin' && filled($payload['kode'] ?? null)
            ? Komponen::where('company_id', $companyId)->where('kode', $payload['kode'])->whereNull('harga')->first()
            : null;

        if ($tersembunyi) {
            if ($fotoPath && $tersembunyi->foto) {
                Storage::disk('public')->delete($tersembunyi->foto);
            }
            $tersembunyi->update(array_merge($payload, [
                'harga' => $harga,
                'is_active' => true,
            ], $fotoPath ? ['foto' => $fotoPath] : []));
        } else {
            Komponen::create(array_merge($payload, $this->hargaKomponenBaru($mode, $harga), [
                'company_id' => $companyId,
                'foto' => $fotoPath,
            ]));
        }

        return redirect()->route(self::HALAMAN[$mode])->with('success', 'Komponen berhasil ditambahkan');
    }

    /**
     * Komponen baru dari Origin langsung dapat harga Sekarang bawaan (origin
     * dinaikkan) supaya dokumen baru tidak memakai Rp 0; dari Sekarang, harga
     * origin dibiarkan kosong.
     */
    private function hargaKomponenBaru(string $mode, int $harga): array
    {
        return $mode === 'sekarang'
            ? ['harga' => null, 'harga_sekarang' => $harga]
            : ['harga' => $harga, 'harga_sekarang' => Komponen::hargaSekarangDari($harga)];
    }

    public function update(Request $request, Komponen $komponen)
    {
        return $this->simpanUbah($request, $komponen, 'origin');
    }

    public function updateSekarang(Request $request, Komponen $komponen)
    {
        return $this->simpanUbah($request, $komponen, 'sekarang');
    }

    private function simpanUbah(Request $request, Komponen $komponen, string $mode)
    {
        $payload = $request->validate([
            'kode' => 'nullable|string|max:50|unique:komponen,kode,' . $komponen->id . ',id,company_id,' . $komponen->company_id,
            'nama' => 'required|string|max:255',
            'spesifikasi' => 'nullable|string',
            'satuan' => 'nullable|string|max:50',
            'harga' => 'required|integer|min:0',
            'is_active' => 'nullable|boolean',
            'foto' => 'nullable|image|max:2048',
            'hapus_foto' => 'nullable|boolean',
        ]);

        $payload['is_active'] = (bool) ($payload['is_active'] ?? true);

        // Hanya harga milik halaman ini yang berubah; harga lainnya tidak disentuh.
        $payload[self::KOLOM_HARGA[$mode]] = (int) $payload['harga'];
        if ($mode !== 'origin') {
            unset($payload['harga']);
        }

        if ($request->hasFile('foto')) {
            if ($komponen->foto) {
                Storage::disk('public')->delete($komponen->foto);
            }
            $payload['foto'] = $request->file('foto')->store('komponen', 'public');
        } elseif ($request->input('hapus_foto')) {
            if ($komponen->foto) {
                Storage::disk('public')->delete($komponen->foto);
            }
            $payload['foto'] = null;
        }

        unset($payload['hapus_foto']);
        $komponen->update($payload);

        return redirect()->route(self::HALAMAN[$mode])->with('success', 'Komponen berhasil diupdate');
    }

    /** Hapus dari Origin: hanya harga origin yang dikosongkan. */
    public function destroy(Komponen $komponen)
    {
        $this->hapusDariOrigin(Komponen::whereKey($komponen->id));

        return redirect()->route(self::HALAMAN['origin'])->with('success', 'Komponen berhasil dihapus');
    }

    /** Hapus dari Sekarang: komponen hilang dari kedua halaman. */
    public function destroySekarang(Komponen $komponen)
    {
        $komponen->delete();

        return redirect()->route(self::HALAMAN['sekarang'])->with('success', 'Komponen berhasil dihapus');
    }

    /**
     * Kosongkan harga origin. Harga Sekarang yang masih kosong diisi dulu dari
     * origin supaya komponen tidak jadi Rp 0 di Komponen Sekarang.
     */
    private function hapusDariOrigin($query): int
    {
        $jumlah = 0;
        $query->whereNotNull('harga')->get()->each(function (Komponen $k) use (&$jumlah) {
            $k->update([
                'harga_sekarang' => $k->harga_sekarang ?? Komponen::hargaSekarangDari((int) $k->harga),
                'harga' => null,
            ]);
            $jumlah++;
        });

        return $jumlah;
    }

    // API endpoint untuk get komponen data
    public function show(Komponen $komponen)
    {
        abort_unless($komponen->is_active, 404);

        return response()->json([
            'id' => $komponen->id,
            'kode' => $komponen->kode,
            'nama' => $komponen->nama,
            'spesifikasi' => $komponen->spesifikasi,
            'satuan' => $komponen->satuan,
            'harga' => $komponen->harga,
            'harga_sekarang' => $komponen->hargaSekarang(),
        ]);
    }

    // API endpoint untuk list komponen aktif. `harga` = origin (dipakai Edit
    // bundle Origin); `harga_sekarang` dipakai Edit bundle Sekarang dan penawaran.
    public function list()
    {
        $komponen = Komponen::query()
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'kode', 'nama', 'spesifikasi', 'satuan', 'harga', 'harga_sekarang'])
            ->map(fn (Komponen $k) => [
                'id' => $k->id,
                'kode' => $k->kode,
                'nama' => $k->nama,
                'spesifikasi' => $k->spesifikasi,
                'satuan' => $k->satuan,
                'harga' => $k->harga,
                'harga_sekarang' => $k->hargaSekarang(),
            ]);

        return response()->json($komponen);
    }

    public function bulkImport(Request $request)
    {
        return $this->impor($request, 'origin');
    }

    public function bulkImportSekarang(Request $request)
    {
        return $this->impor($request, 'sekarang');
    }

    /**
     * Import CSV (nama, kode, satuan, harga). Kolom harga diisikan ke harga milik
     * halaman yang mengimpor. Komponen yang sudah ada (kode sama) hanya diubah
     * harga halaman itu; komponen baru mengikuti aturan hargaKomponenBaru().
     */
    private function impor(Request $request, string $mode)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:10240', // Max 10MB
        ]);

        $kolomHarga = self::KOLOM_HARGA[$mode];
        $halaman = self::HALAMAN[$mode];
        $companyId = $this->currentCompanyId($request->user());

        $file = $request->file('csv_file');
        $path = $file->getRealPath();

        // Open and read CSV file
        if (($handle = fopen($path, 'r')) !== false) {
            // Skip header row
            $header = fgetcsv($handle);

            $imported = 0;
            $updated = 0;
            $errors = [];

            while (($row = fgetcsv($handle)) !== false) {
                // Skip if all columns are empty
                if (empty(array_filter($row))) {
                    continue;
                }

                // Extract columns based on CSV structure: nama, kode, satuan, harga
                $nama = trim($row[0] ?? '');
                $kode = trim($row[1] ?? '');
                $satuan = trim($row[2] ?? '');
                $hargaStr = trim($row[3] ?? '');

                // Skip if nama is empty
                if (empty($nama)) {
                    continue;
                }

                // Parse harga - remove quotes and thousand separators (commas)
                $hargaStr = str_replace(['"', ','], '', $hargaStr);
                $harga = (int) $hargaStr;

                try {
                    $existing = $kode !== ''
                        ? Komponen::where('company_id', $companyId)->where('kode', $kode)->first()
                        : null;

                    if ($existing) {
                        $existing->update([
                            'nama' => $nama,
                            'satuan' => $satuan ?: null,
                            $kolomHarga => $harga,
                            'is_active' => true,
                        ]);
                        $updated++;
                    } else {
                        Komponen::create(array_merge([
                            'company_id' => $companyId,
                            'kode' => $kode ?: null,
                            'nama' => $nama,
                            'satuan' => $satuan ?: null,
                            'is_active' => true,
                        ], $this->hargaKomponenBaru($mode, $harga)));
                        $imported++;
                    }
                } catch (\Exception $e) {
                    $errors[] = "Baris '{$nama}': " . $e->getMessage();
                }
            }

            fclose($handle);

            $message = "Import selesai. {$imported} data baru ditambahkan, {$updated} data diupdate.";

            if (count($errors) > 0) {
                $message .= ' Dengan ' . count($errors) . ' error.';
            }

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'message' => $message,
                    'imported' => $imported,
                    'updated' => $updated,
                    'errors' => $errors,
                ]);
            }

            return redirect()->route($halaman)->with('success', $message);
        }

        return redirect()->route($halaman)->with('error', 'Gagal membaca file CSV');
    }

    public function bulkDelete(Request $request)
    {
        return $this->hapusBanyak($request, 'origin');
    }

    public function bulkDeleteSekarang(Request $request)
    {
        return $this->hapusBanyak($request, 'sekarang');
    }

    private function hapusBanyak(Request $request, string $mode)
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'exists:komponen,id',
        ]);

        $query = Komponen::query()->whereIn('id', $request->ids);
        $count = $mode === 'sekarang' ? $query->delete() : $this->hapusDariOrigin($query);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'message' => "{$count} komponen berhasil dihapus",
                'count' => $count,
            ]);
        }

        return redirect()->route(self::HALAMAN[$mode])->with('success', "{$count} komponen berhasil dihapus");
    }
}
