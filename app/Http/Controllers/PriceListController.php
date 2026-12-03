<?php

namespace App\Http\Controllers;

use App\Models\Komponen;
use App\Models\Product;
use App\Models\ProductDetail;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Bundle dan rinciannya milik bersama Bundle Origin dan Bundle Sekarang; yang
 * berbeda hanya harga rincian:
 *   - Origin   (`harga`, `subtotal`) : pembanding, diedit di Edit Bundle Origin.
 *   - Sekarang (`harga_sekarang`)    : dipakai dokumen baru, diedit di Edit Bundle Sekarang.
 * Halaman Sekarang memakai rute *_sekarang (izin view-harga-sekarang). Aksi yang
 * dipakai kedua halaman (simpan bundle, duplikat) kembali ke halaman Sekarang
 * bila form mengirim `kembali=sekarang`.
 *
 * Rincian tanpa harga origin tidak tampil di halaman Origin, dan bundle yang
 * semua rinciannya begitu tidak tampil di Bundle Origin. Hapus di Origin hanya
 * mengosongkan harga origin (data tetap ada di Sekarang); hapus di Sekarang
 * menghapus dari keduanya.
 */
class PriceListController extends Controller
{
    private const HALAMAN_DAFTAR = ['origin' => 'price_list.index', 'sekarang' => 'price_list.sekarang'];

    private const HALAMAN_DETAIL = ['origin' => 'price_list.show', 'sekarang' => 'price_list.show_sekarang'];

    private const HALAMAN_EDIT = ['origin' => 'price_list.edit', 'sekarang' => 'price_list.edit_sekarang'];

    public function index(Request $request)
    {
        [$data, $q, $perPage] = $this->daftarBundle($request);

        return view('price_list.index', compact('data', 'q', 'perPage'));
    }

    /**
     * Daftar "Bundle Sekarang": bundle yang sama dengan total harga Sekarang
     * (qty x harga Sekarang tiap rincian) di samping total origin.
     */
    public function sekarang(Request $request)
    {
        [$data, $q, $perPage] = $this->daftarBundle($request, true);

        return view('price_list.sekarang', compact('data', 'q', 'perPage'));
    }

    public function showSekarang(Product $product)
    {
        $product->load(['details' => fn($q) => $q->orderBy('urutan')]);

        $unitPrice = 0;
        foreach ($product->details as $d) {
            $unitPrice += $d->hargaSekarang();
        }

        return view('price_list.show_sekarang', compact('product', 'unitPrice'));
    }

    private function daftarBundle(Request $request, bool $denganRincian = false): array
    {
        $q = trim((string) $request->query('q', ''));
        $perPage = (int) $request->query('per_page', 15);
        if (!in_array($perPage, [10, 15, 25, 50, 100]))
            $perPage = 15;

        $data = Product::query()
            ->withCount('details')
            ->withSum('details', 'subtotal')
            ->when($denganRincian, fn ($query) => $query->with('details:id,product_id,urutan,qty,harga,harga_sekarang'))
            // Bundle Origin: bundle kosong, atau yang masih punya rincian ber-harga origin.
            ->when(! $denganRincian, fn ($query) => $query->where(fn ($ada) => $ada
                ->whereDoesntHave('details')
                ->orWhereHas('details', fn ($d) => $d->whereNotNull('harga'))))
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

        return [$data, $q, $perPage];
    }

    public function create(Request $request)
    {
        $mode = $this->modeKembali($request);

        return view('price_list.create', compact('mode'));
    }

    /** Halaman asal aksi bersama: Sekarang hanya bila diminta dan boleh. */
    private function modeKembali(Request $request): string
    {
        return $request->input('kembali') === 'sekarang'
            && $request->user()?->hasPermission('view-harga-sekarang') ? 'sekarang' : 'origin';
    }

    public function store(Request $request)
    {
        $companyId = (int) $this->currentCompanyId($request->user());

        $payload = $request->validate([
            'kode' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('products', 'kode'),
            ],
            'nama' => ['required', 'string', 'max:255'],
            'satuan' => ['nullable', 'string', 'max:50'],
            'deskripsi' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'foto' => ['nullable', 'image', 'max:2048'],
        ], [
            'kode.unique' => 'Kode bundle sudah dipakai. Gunakan kode lain.',
        ]);

        $kode = trim((string) ($payload['kode'] ?? ''));
        $kode = $kode !== '' ? $kode : null;

        try {
            $fotoPath = null;
            if ($request->hasFile('foto')) {
                $fotoPath = $request->file('foto')->store('products', 'public');
            }

            $product = Product::create([
                'company_id' => $companyId,
                'kode' => $kode,
                'nama' => $payload['nama'],
                'satuan' => $payload['satuan'] ?? null,
                'deskripsi' => $payload['deskripsi'] ?? null,
                'is_active' => (bool) ($payload['is_active'] ?? true),
                'foto' => $fotoPath,
            ]);
        } catch (QueryException $e) {
            if ($this->isDuplicateKodeError($e)) {
                return back()->withInput()->withErrors([
                    'kode' => 'Kode bundle sudah dipakai. Gunakan kode lain.',
                ]);
            }

            throw $e;
        }

        return redirect()->route(self::HALAMAN_DETAIL[$this->modeKembali($request)], $product->id);
    }

    public function show(Product $product)
    {
        $product->load(['details' => fn($q) => $q->whereNotNull('harga')->orderBy('urutan')]);

        $unitPrice = 0;
        foreach ($product->details as $d) {
            $unitPrice += (int) ($d->harga ?? 0);
        }

        return view('price_list.show', compact('product', 'unitPrice'));
    }

    public function edit(Product $product)
    {
        return $this->halamanEdit($product, 'origin');
    }

    public function editSekarang(Product $product)
    {
        return $this->halamanEdit($product, 'sekarang');
    }

    private function halamanEdit(Product $product, string $mode)
    {
        $this->muatRincian($product, $mode);

        return view('price_list.edit', compact('product', 'mode'));
    }

    /** Rincian untuk tabel halaman; Origin hanya rincian yang punya harga origin. */
    private function muatRincian(Product $product, string $mode): void
    {
        $product->load(['details' => fn ($q) => $q
            ->when($mode === 'origin', fn ($q) => $q->whereNotNull('harga'))
            ->orderBy('urutan')->orderBy('id')]);
    }

    public function update(Request $request, Product $product)
    {
        $payload = $request->validate([
            'kode' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('products', 'kode')->ignore($product->id),
            ],
            'nama' => ['required', 'string', 'max:255'],
            'satuan' => ['nullable', 'string', 'max:50'],
            'deskripsi' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'foto' => ['nullable', 'image', 'max:2048'],
            'hapus_foto' => ['nullable', 'boolean'],
        ], [
            'kode.unique' => 'Kode bundle sudah dipakai. Gunakan kode lain.',
        ]);

        $kode = trim((string) ($payload['kode'] ?? ''));
        $kode = $kode !== '' ? $kode : null;

        try {
            $updateData = [
                'kode' => $kode,
                'nama' => $payload['nama'],
                'satuan' => $payload['satuan'] ?? null,
                'deskripsi' => $payload['deskripsi'] ?? null,
                'is_active' => (bool) ($payload['is_active'] ?? true),
            ];

            if ($request->hasFile('foto')) {
                if ($product->foto) {
                    Storage::disk('public')->delete($product->foto);
                }
                $updateData['foto'] = $request->file('foto')->store('products', 'public');
            } elseif ($request->input('hapus_foto')) {
                if ($product->foto) {
                    Storage::disk('public')->delete($product->foto);
                }
                $updateData['foto'] = null;
            }

            $product->update($updateData);
        } catch (QueryException $e) {
            if ($this->isDuplicateKodeError($e)) {
                return back()->withInput()->withErrors([
                    'kode' => 'Kode bundle sudah dipakai. Gunakan kode lain.',
                ]);
            }

            throw $e;
        }

        return redirect()->route(self::HALAMAN_DETAIL[$this->modeKembali($request)], $product->id);
    }

    /**
     * Hapus dari Bundle Origin: harga origin semua rincian dikosongkan, bundle
     * tetap ada di Bundle Sekarang. Bundle tanpa rincian langsung dihapus.
     */
    public function destroy(Product $product)
    {
        if ($product->details()->exists()) {
            $this->kosongkanHargaOrigin($product->details()->getQuery());
        } else {
            $product->delete();
        }

        return redirect()->route(self::HALAMAN_DAFTAR['origin']);
    }

    /** Hapus dari Bundle Sekarang: bundle hilang dari kedua halaman. */
    public function destroySekarang(Product $product)
    {
        $product->delete();

        return redirect()->route(self::HALAMAN_DAFTAR['sekarang']);
    }

    /**
     * Kosongkan harga origin rincian. Harga Sekarang yang masih kosong diisi
     * dulu dari origin supaya rincian tidak jadi Rp 0 di Bundle Sekarang.
     */
    private function kosongkanHargaOrigin($query): void
    {
        $query->whereNotNull('harga')->get()->each(fn (ProductDetail $d) => $d->update([
            'harga_sekarang' => $d->harga_sekarang ?? Komponen::hargaSekarangDari((int) $d->harga),
            'harga' => null,
            'subtotal' => 0,
        ]));
    }

    public function addDetail(Request $request, Product $product)
    {
        return $this->tambahRincian($request, $product, 'origin');
    }

    public function addDetailSekarang(Request $request, Product $product)
    {
        return $this->tambahRincian($request, $product, 'sekarang');
    }

    /**
     * Rincian baru dari Edit Origin langsung dapat harga Sekarang bawaan (origin
     * dinaikkan) supaya bundle di dokumen baru tidak Rp 0; dari Edit Sekarang,
     * harga origin dibiarkan kosong.
     */
    private function tambahRincian(Request $request, Product $product, string $mode)
    {
        $payload = $this->validasiRincian($request);

        return DB::transaction(function () use ($request, $payload, $product, $mode) {
            $urutan = (int) ProductDetail::where('product_id', $product->id)->max('urutan');
            $urutan = $urutan > 0 ? $urutan + 1 : 1;

            $qty = (float) $payload['qty'];
            $harga = (int) $payload['harga'];
            $hargaOrigin = $mode === 'sekarang' ? null : $harga;

            ProductDetail::create([
                'product_id' => $product->id,
                'urutan' => $urutan,
                'nama' => $payload['nama'],
                'spesifikasi' => $payload['spesifikasi'] ?? null,
                'qty' => $qty,
                'satuan' => $payload['satuan'] ?? null,
                'harga' => $hargaOrigin,
                'harga_sekarang' => $mode === 'sekarang' ? $harga : Komponen::hargaSekarangDari($harga),
                'subtotal' => $this->subtotalOrigin($qty, $hargaOrigin),
            ]);

            if ($this->wantsPartial($request)) {
                return $this->partialRincian($product, $mode);
            }

            return redirect()->route(self::HALAMAN_DETAIL[$mode], $product->id);
        });
    }

    public function updateDetail(Request $request, Product $product, ProductDetail $detail)
    {
        return $this->ubahRincian($request, $product, $detail, 'origin');
    }

    public function updateDetailSekarang(Request $request, Product $product, ProductDetail $detail)
    {
        return $this->ubahRincian($request, $product, $detail, 'sekarang');
    }

    /**
     * Nama, spesifikasi, qty, dan satuan milik bersama; harga yang berubah hanya
     * harga halaman ini. Subtotal origin dihitung ulang karena qty bisa berubah.
     */
    private function ubahRincian(Request $request, Product $product, ProductDetail $detail, string $mode)
    {
        if ((int) $detail->product_id !== (int) $product->id)
            abort(404);

        $payload = $this->validasiRincian($request);

        $qty = (float) $payload['qty'];
        $harga = (int) $payload['harga'];

        $data = [
            'nama' => $payload['nama'],
            'spesifikasi' => $payload['spesifikasi'] ?? null,
            'qty' => $qty,
            'satuan' => $payload['satuan'] ?? null,
        ];

        if ($mode === 'sekarang') {
            $data['harga_sekarang'] = $harga;
            $hargaOrigin = $detail->harga;
        } else {
            $data['harga'] = $harga;
            $hargaOrigin = $harga;
        }
        $data['subtotal'] = $this->subtotalOrigin($qty, $hargaOrigin);

        $detail->update($data);

        if ($this->wantsPartial($request)) {
            return $this->partialRincian($product, $mode);
        }

        return redirect()->route(self::HALAMAN_EDIT[$mode], $product->id);
    }

    private function validasiRincian(Request $request): array
    {
        return $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'spesifikasi' => ['nullable', 'string'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'satuan' => ['nullable', 'string', 'max:50'],
            'harga' => ['required', 'integer', 'min:0'],
        ]);
    }

    private function subtotalOrigin(float $qty, ?int $hargaOrigin): int
    {
        return $hargaOrigin === null ? 0 : (int) round($qty * $hargaOrigin);
    }

    public function deleteDetail(Request $request, Product $product, ProductDetail $detail)
    {
        return $this->hapusRincian($request, $product, $detail, 'origin');
    }

    public function deleteDetailSekarang(Request $request, Product $product, ProductDetail $detail)
    {
        return $this->hapusRincian($request, $product, $detail, 'sekarang');
    }

    private function hapusRincian(Request $request, Product $product, ProductDetail $detail, string $mode)
    {
        if ((int) $detail->product_id !== (int) $product->id)
            abort(404);

        if ($mode === 'origin') {
            // Hanya hilang dari Origin; rincian tetap ada di Bundle Sekarang.
            $this->kosongkanHargaOrigin(ProductDetail::whereKey($detail->id));
        } else {
            $detail->delete();
            $this->reorderDetails($product->id);
        }

        if ($this->wantsPartial($request)) {
            return $this->partialRincian($product, $mode);
        }

        return redirect()->route(self::HALAMAN_EDIT[$mode], $product->id);
    }

    public function duplicate(Request $request, Product $product)
    {
        $product->load('details');
        $mode = $this->modeKembali($request);

        return DB::transaction(function () use ($product, $mode) {
            $new = Product::create([
                'company_id' => $product->company_id,
                'kode' => null,
                'nama' => $product->nama . ' (Copy)',
                'satuan' => $product->satuan,
                'deskripsi' => $product->deskripsi,
                'is_active' => $product->is_active,
            ]);

            foreach ($product->details as $d) {
                ProductDetail::create([
                    'product_id' => $new->id,
                    'urutan' => $d->urutan,
                    'nama' => $d->nama,
                    'spesifikasi' => $d->spesifikasi,
                    'qty' => (float) ($d->qty ?? 1),
                    'satuan' => $d->satuan,
                    'harga' => $d->harga,
                    'harga_sekarang' => $d->harga_sekarang,
                    'subtotal' => (int) ($d->subtotal ?? 0),
                ]);
            }

            $this->reorderDetails($new->id);

            return redirect()->route(self::HALAMAN_DETAIL[$mode], $new->id);
        });
    }

    private function reorderDetails(int $productId): void
    {
        $rows = ProductDetail::where('product_id', $productId)->orderBy('urutan')->orderBy('id')->get(['id']);
        $n = 1;
        foreach ($rows as $r) {
            ProductDetail::where('id', $r->id)->update(['urutan' => $n++]);
        }
    }

    public function detailsPartial(Product $product)
    {
        return $this->partialRincian($product, 'origin');
    }

    private function partialRincian(Product $product, string $mode)
    {
        $this->muatRincian($product, $mode);

        return view('price_list.partials.details_table', compact('product', 'mode'));
    }

    private function wantsPartial(Request $request): bool
    {
        return $request->header('X-Requested-With') === 'XMLHttpRequest' || $request->expectsJson();
    }

    public function reorderDetail(Request $request, Product $product)
    {
        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $ids = array_map('intval', $payload['ids']);
        $semua = ProductDetail::where('product_id', $product->id)
            ->orderBy('urutan')->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (count(array_unique($ids)) !== count($ids) || array_diff($ids, $semua) !== []) {
            return response()->json(['message' => 'Data detail tidak valid.'], 422);
        }

        // Tab Origin hanya mengirim rincian yang tampil di sana. Rincian lain
        // tetap di posisinya; rincian yang dikirim mengisi posisi mereka sendiri
        // sesuai urutan baru.
        $antrean = $ids;
        $n = 1;
        foreach ($semua as $id) {
            $idBaru = in_array($id, $ids, true) ? array_shift($antrean) : $id;
            ProductDetail::where('product_id', $product->id)
                ->where('id', $idBaru)
                ->update(['urutan' => $n++]);
        }

        return response()->json(['message' => 'Urutan rincian diperbarui']);
    }

    public function bulkImport(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:10240',
        ]);

        $file = $request->file('csv_file');
        $path = $file->getRealPath();

        if (($handle = fopen($path, 'r')) === false) {
            return redirect()->route('price_list.index')->with('error', 'Gagal membaca file CSV');
        }

        $header = fgetcsv($handle);
        $headerMap = $this->mapCsvHeader($header);

        $imported = 0;
        $updated = 0;
        $errors = [];

        while (($row = fgetcsv($handle)) !== false) {
            if (empty(array_filter($row))) {
                continue;
            }

            $data = $this->extractProductRow($row, $headerMap);

            if ($data['nama'] === '') {
                continue;
            }

            $payload = [
                'kode' => $data['kode'] !== '' ? $data['kode'] : null,
                'nama' => $data['nama'],
                'satuan' => $data['satuan'] !== '' ? $data['satuan'] : null,
                'deskripsi' => $data['deskripsi'] !== '' ? $data['deskripsi'] : null,
            ];

            try {
                $isActive = $this->parseCsvBoolean($data['is_active']);
                if ($payload['kode']) {
                    $existing = Product::where('kode', $payload['kode'])->first();
                    if ($existing) {
                        if ($isActive !== null) {
                            $payload['is_active'] = $isActive;
                        }
                        $existing->update($payload);
                        $updated++;
                        continue;
                    }
                }

                if ($isActive === null) {
                    $payload['is_active'] = true;
                } else {
                    $payload['is_active'] = $isActive;
                }

                Product::create(array_merge($payload, [
                    'company_id' => $this->currentCompanyId($request->user()),
                ]));
                $imported++;
            } catch (\Exception $e) {
                $errors[] = "Baris '{$data['nama']}': " . $e->getMessage();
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

        return redirect()->route('price_list.index')->with('success', $message);
    }

    private function mapCsvHeader(?array $header): array
    {
        if (empty($header)) {
            return [];
        }

        $map = [];
        foreach ($header as $i => $col) {
            $key = strtolower(trim((string) $col));
            if ($key === 'kode')
                $map['kode'] = $i;
            if ($key === 'nama')
                $map['nama'] = $i;
            if ($key === 'satuan')
                $map['satuan'] = $i;
            if ($key === 'deskripsi')
                $map['deskripsi'] = $i;
            if (in_array($key, ['is_active', 'active', 'status'], true))
                $map['is_active'] = $i;
        }

        return $map;
    }

    private function extractProductRow(array $row, array $headerMap): array
    {
        if (!empty($headerMap)) {
            return [
                'kode' => trim((string) ($row[$headerMap['kode']] ?? '')),
                'nama' => trim((string) ($row[$headerMap['nama']] ?? '')),
                'satuan' => trim((string) ($row[$headerMap['satuan']] ?? '')),
                'deskripsi' => trim((string) ($row[$headerMap['deskripsi']] ?? '')),
                'is_active' => trim((string) ($row[$headerMap['is_active']] ?? '')),
            ];
        }

        return [
            'kode' => trim((string) ($row[0] ?? '')),
            'nama' => trim((string) ($row[1] ?? '')),
            'satuan' => trim((string) ($row[2] ?? '')),
            'deskripsi' => trim((string) ($row[3] ?? '')),
            'is_active' => trim((string) ($row[4] ?? '')),
        ];
    }

    private function parseCsvBoolean(string $value): ?bool
    {
        $value = strtolower(trim($value));
        if ($value === '')
            return null;
        if (in_array($value, ['1', 'true', 'ya', 'yes', 'aktif', 'active'], true))
            return true;
        if (in_array($value, ['0', 'false', 'no', 'tidak', 'nonaktif', 'inactive'], true))
            return false;
        return null;
    }

    private function isDuplicateKodeError(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (string) ($e->errorInfo[1] ?? '');
        $message = strtolower($e->getMessage());

        if (!in_array($sqlState, ['23000', '23505'], true)) {
            return false;
        }

        if (str_contains($message, 'products_kode_unique') || str_contains($message, 'duplicate') || $driverCode === '1062') {
            return true;
        }

        return false;
    }
}
