<?php

namespace App\Http\Controllers;

use App\Models\AlurPenawaran;
use App\Models\Approval;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Penawaran;
use App\Models\PenawaranAttachment;
use App\Models\PenawaranCover;
use App\Models\PenawaranItem;
use App\Models\PenawaranItemDetail;
use App\Models\PenawaranSignature;
use App\Models\PenawaranTerm;
use App\Models\PenawaranValidity;
use App\Models\PenghapusanPenawaran;
use App\Models\Pic;
use App\Models\Product;
use App\Services\PenyusunPenawaran;
use App\Services\TandaTanganDokumen;
use App\Services\XlsxWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Symfony\Component\Process\Process;

class PenawaranController extends Controller
{
    private const SUKET_PP_55_ATTACHMENT = 'Suket PP 55 Tahun 2022 - CV Arta Solusindo.pdf';

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $user = auth()->user();
        $canViewAll = $this->canViewAllPenawaran($user);
        $companyId = $this->currentCompanyId($user);
        $companyFilterId = $this->resolvePenawaranCompanyFilterId($request, $canViewAll);
        $filterCompanies = $canViewAll
            ? Company::query()->orderBy('name')->get(['id', 'name', 'code'])
            : collect();
        $statusFilter = $this->normalizePenawaranStatus((string) $request->query('status', 'all'));
        $sortFilter = $this->normalizePenawaranSort((string) $request->query('sort', 'newest'));
        $perPage = $this->normalizePenawaranPageSize((int) $request->query('per_page', 15));
        $hasGoalColumn = \Illuminate\Support\Facades\Schema::hasColumn('penawaran', 'is_goal');

        // Rentang tanggal aktif hanya jika user memilih periode.
        $dateFrom = $request->filled('date_from') ? $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? $request->query('date_to') : null;

        // Closure filter tanggal untuk dipakai di semua query
        $applyDateRange = function ($query) use ($dateFrom, $dateTo) {
            if ($dateFrom) {
                $query->where('penawaran.updated_at', '>=', $dateFrom.' 00:00:00');
            }

            if ($dateTo) {
                $query->where('penawaran.updated_at', '<=', $dateTo.' 23:59:59');
            }
        };

        $baseQuery = Penawaran::query()
            ->leftJoin('doc_numbers as dn', 'dn.id', '=', 'penawaran.doc_number_id')
            ->leftJoin('approvals as list_approval', 'list_approval.id', '=', 'penawaran.approval_id')
            // Penawaran paperless dari Permohonan Harga dikelola di alur Usulan,
            // bukan di Daftar Penawaran mandiri. Penawaran dari usulan internal
            // tidak punya halaman di sana, jadi tetap tampil di daftar ini.
            ->whereDoesntHave('usulan', fn ($query) => $query->penawaranHarga())
            ->tap(fn ($query) => $this->applyPenawaranListAccess($query, $user, $canViewAll, $companyId, $companyFilterId))
            ->when($q !== '', function ($query) use ($q) {
                $tokens = array_filter(array_map('trim', explode(' ', $q)));
                foreach ($tokens as $token) {
                    $query->where(function ($qq) use ($token) {
                        $qq->where('penawaran.judul', 'like', "%{$token}%")
                            ->orWhere('penawaran.instansi_tujuan', 'like', "%{$token}%")
                            ->orWhereHas('docNumber', fn ($qd) => $qd->where('doc_no', 'like', "%{$token}%"));
                    });
                }
            })
            ->tap($applyDateRange)
            ->where(function ($query) {
                $query->whereNull('list_approval.id')
                    ->orWhere(function ($approvalQuery) {
                        $approvalQuery
                            ->where(function ($moduleQuery) {
                                $moduleQuery->whereNull('list_approval.module')
                                    ->orWhere('list_approval.module', '!=', 'penghapusan');
                            })
                            ->where(function ($statusQuery) {
                                $statusQuery->whereNull('list_approval.status')
                                    ->orWhere('list_approval.status', '!=', 'dihapus');
                            });
                    });
            });

        $statusCounts = ['all' => (clone $baseQuery)->count('penawaran.id')];
        foreach (['waiting', 'approved', 'rejected', 'goal'] as $status) {
            $statusQuery = clone $baseQuery;
            $this->applyPenawaranStatusFilter($statusQuery, $status, $hasGoalColumn);
            $statusCounts[$status] = $statusQuery->count('penawaran.id');
        }

        $dataQuery = clone $baseQuery;
        $this->applyPenawaranStatusFilter($dataQuery, $statusFilter, $hasGoalColumn);
        $this->applyPenawaranListOrdering($dataQuery, $sortFilter, $companyId, $companyFilterId, $hasGoalColumn);

        $data = $dataQuery
            ->with(['docNumber', 'approval', 'pic', 'items.details'])
            ->select('penawaran.*')
            ->paginate($perPage)
            ->withQueryString();

        // ── Hitung total semua penawaran yang sudah disetujui ──
        $totalDisetujui = 0;
        $jumlahDisetujui = 0;

        $approvedQuery = (clone $baseQuery)
            ->with(['approval', 'items.details'])
            ->where('list_approval.status', 'disetujui')
            ->where('list_approval.module', 'penawaran')
            ->select('penawaran.*')
            ->get();

        foreach ($approvedQuery as $pnw) {
            $totalDisetujui += $pnw->calcGrandTotal();
            $jumlahDisetujui++;
        }

        // ── Hitung total penawaran yang sudah Goal ──
        $totalGoal = 0;
        $jumlahGoal = 0;

        $goalQuery = $hasGoalColumn
            ? (clone $baseQuery)
                ->with(['items.details'])
                ->where('penawaran.is_goal', true)
                ->select('penawaran.*')
                ->get()
            : collect();

        foreach ($goalQuery as $pnw) {
            $totalGoal += $pnw->calcGrandTotal();
            $jumlahGoal++;
        }

        // ── Persentase konversi disetujui → goal ──
        $pctJumlah = $jumlahDisetujui > 0 ? round(($jumlahGoal / $jumlahDisetujui) * 100, 1) : 0;
        $pctNilai = $totalDisetujui > 0 ? round(($totalGoal / $totalDisetujui) * 100, 1) : 0;

        return view('penawaran.index', compact(
            'data',
            'q',
            'dateFrom',
            'dateTo',
            'totalDisetujui',
            'jumlahDisetujui',
            'totalGoal',
            'jumlahGoal',
            'pctJumlah',
            'pctNilai',
            'canViewAll',
            'companyFilterId',
            'filterCompanies',
            'statusFilter',
            'statusCounts',
            'sortFilter',
            'perPage'
        ));
    }

    public function create()
    {
        $pics = Pic::query()
            ->orderBy('nama')
            ->get(['id', 'nama', 'instansi']);

        return view('penawaran.create', compact('pics'));
    }

    public function store(Request $request)
    {
        $payload = $request->validate([
            'judul' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string'],
            'id_pic' => ['nullable', 'exists:pics,id'],
        ]);

        $user = auth()->user();
        $penawaran = app(PenyusunPenawaran::class)->buat($user, (int) $this->currentCompanyId($user), $payload);

        return redirect()->route('penawaran.index', $penawaran->id);
    }

    public function show(Penawaran $penawaran)
    {
        $user = auth()->user();
        $this->ensurePenawaranViewAccess($penawaran, $user);

        // Penawaran yang lahir dari Permohonan Harga memiliki halaman dan PDF
        // tersendiri. Jangan pernah membukanya dengan tampilan Penawaran umum.
        // Usulan internal (tanpa target perusahaan) tidak punya halaman di modul
        // Penawaran Harga, jadi mengalihkannya ke sana hanya bikin redirect loop.
        $requestQuotation = $penawaran->usulan()->first();
        if ($requestQuotation && $requestQuotation->belongsToPenawaranHarga()) {
            return redirect()->route('penawaran-harga.quotation.show', $requestQuotation);
        }

        $penawaran->load([
            'docNumber',
            'company',
            'cover',
            'validity',
            'terms' => function ($q) {
                $q->orderByRaw('COALESCE(parent_id, 0), urutan, id');
            },
            'signatures',
            'sharedCompanies',
            'attachments',
            'items.details',
            'usulan',
            'approval.steps',
        ]);

        $visibilityCompanies = Company::query()->orderBy('name')->get(['id', 'name', 'code']);

        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('nama')
            ->get(['id', 'kode', 'nama']);

        $approval = $penawaran->approval;
        $stepAktif = null;
        $bolehApproveStep = false;
        $m = null; // 🔥 TAMBAHKAN INI

        if ($approval && $approval->status === 'menunggu') {

            $m = $approval->module === 'penghapusan_penawaran'
                ? 'penghapusan'
                : 'penawaran';

            $stepAktif = $approval->steps
                ->where('step_order', $approval->current_step)
                ->first();

            if ($stepAktif && $stepAktif->status === 'menunggu') {
                $akses = $stepAktif->akses_approve ?? [];
                $userId = (int) ($akses['user_id'] ?? 0);

                $bolehApproveStep = $this->isSuperadmin($user) || $userId === (int) $user->id;
            }
        }

        return view('penawaran.show', compact(
            'penawaran',
            'products',
            'approval',
            'stepAktif',
            'bolehApproveStep',
            'm',
            'visibilityCompanies'
        ));
    }

    public function edit(Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);
        $penawaran->load(['cover', 'validity']);
        $pics = Pic::query()->orderBy('nama')->get();

        return view('penawaran.edit', compact('penawaran', 'pics'));
    }

    public function update(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'judul' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string'],
            'id_pic' => ['nullable', 'exists:pics,id'],
        ]);

        if (! empty($payload['id_pic'])) {
            Pic::findOrFail($payload['id_pic']);
        }

        $penawaran->update([
            'judul' => $payload['judul'] ?? null,
            'id_pic' => $payload['id_pic'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
            'date_updated' => now()->timestamp,
        ]);

        return redirect()->route('penawaran.show', $penawaran->id);
    }

    public function destroy(Penawaran $penawaran)
    {
        $this->ensurePenawaranDestructiveAccess($penawaran);

        // $penawaran->delete();
        // return redirect()->route('penawaran.index');
        DB::transaction(function () use ($penawaran) {

            $approval = $penawaran->approval;

            // ===============================
            // 1️⃣ CEK: masih di approval awal?
            // ===============================
            $bolehHapusLangsung = false;

            if (! $approval) {
                // Belum pernah masuk approval
                $bolehHapusLangsung = true;
            } elseif ($approval->module === 'penawaran' && $approval->current_step == 1 && $approval->status === 'menunggu') {
                // Masih step 1 approval penawaran
                $bolehHapusLangsung = true;
            }

            $approval->update([
                'status' => 'dihapus',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            // ===============================
            // 2️⃣ Jika boleh hapus langsung
            // ===============================
            if ($bolehHapusLangsung) {

                PenghapusanPenawaran::create([
                    'nomor_penghapusan' => 'DEL-'.str_pad($penawaran->id, 6, '0', STR_PAD_LEFT),
                    'tanggal_penghapusan' => now(),
                    'metode' => 'hapus',
                    'alasan' => 'Dihapus langsung saat masih tahap awal approval',
                    'dibuat_oleh' => auth()->id(),
                    'penawaran_id' => $penawaran->id,
                    'approval_id' => $approval?->id, // bisa null
                    'deleted_by' => auth()->id(),
                    'deleted_at' => now(),
                    'keterangan' => 'Dihapus langsung saat masih tahap awal approval',
                ]);

                // Soft delete penawaran
                // $penawaran->delete();

                return;
            }

            // ===============================
            // 3️⃣ Jika sudah masuk proses approval → arahkan ke request delete
            // ===============================
            throw new \Exception('Penawaran sudah masuk proses approval. Gunakan fitur pengajuan penghapusan.');
        });

        return redirect()->route('penawaran.index')
            ->with('success', 'Penawaran berhasil dihapus.');
    }

    public function duplicate(Penawaran $penawaran)
    {
        $this->ensurePenawaranViewAccess($penawaran);

        return DB::transaction(function () use ($penawaran) {
            $actor = auth()->user();
            $sourceCompanyId = (int) $penawaran->company_id;
            $actorCompanyId = (int) $this->currentCompanyId($actor);

            // Jika menduplikasi penawaran milik perusahaan lain (mis. CV menyalin
            // penawaran PT yang dibagikan ke CV), salinan "diadopsi" oleh perusahaan
            // penyalin: nomor baru ikut urutan perusahaan penyalin dan kop memakai
            // logo & nama perusahaan penyalin, walaupun isinya berasal dari PT.
            $adopt = $actorCompanyId > 0 && $actorCompanyId !== $sourceCompanyId;
            $targetCompanyId = $adopt ? $actorCompanyId : $sourceCompanyId;
            $ownerId = ($adopt || $actorCompanyId === $sourceCompanyId)
                ? (int) $actor->id
                : (int) $penawaran->id_user;

            // Load everything we need to copy
            $penawaran->load([
                'cover',
                'validity',
                'items.details',
                'terms',
                'signatures',
            ]);

            // 1. New doc number (ikut urutan perusahaan tujuan)
            $docNumber = app(PenyusunPenawaran::class)->nomorDokumen($targetCompanyId, $ownerId);

            // 2. New penawaran record
            $new = Penawaran::create([
                'company_id' => $targetCompanyId,
                'id_pic' => $adopt ? null : $penawaran->id_pic,
                'id_user' => $ownerId,
                'doc_number_id' => $docNumber->id,
                'approval_id' => null,
                'date_created' => now()->timestamp,
                'date_updated' => now()->timestamp,
                'judul' => '[COPY] '.($penawaran->judul ?? ''),
                'catatan' => $penawaran->catatan,
                'instansi_tujuan' => $penawaran->instansi_tujuan ?? null,
                'nama_pekerjaan' => $penawaran->nama_pekerjaan ?? null,
                'lokasi_pekerjaan' => $penawaran->lokasi_pekerjaan ?? null,
                'tanggal_penawaran' => $penawaran->tanggal_penawaran ?? null,
                'discount_enabled' => $penawaran->discount_enabled,
                'discount_type' => $penawaran->discount_type,
                'discount_value' => $penawaran->discount_value,
                'tax_enabled' => $penawaran->tax_enabled,
                'tax_rate' => $penawaran->tax_rate,
            ]);

            // 3. Cover
            if ($adopt) {
                // Adopsi lintas perusahaan: pertahankan isi cover, tetapi ganti
                // identitas kop (nama, alamat, kontak, logo) ke perusahaan penyalin.
                $company = \App\Models\Company::find($targetCompanyId);
                $src = $penawaran->cover;
                PenawaranCover::create([
                    'penawaran_id' => $new->id,
                    'judul_cover' => $src?->judul_cover ?? 'Dokumen Penawaran',
                    'subjudul' => $src?->subjudul ?? $new->judul,
                    'perusahaan_nama' => $company?->name ?? 'CV. ARTA SOLUSINDO',
                    'perusahaan_alamat' => $company?->address,
                    'perusahaan_email' => $company?->email,
                    'perusahaan_telp' => $company?->phone,
                    'logo_path' => $company?->logo_path,
                    'intro_text' => $src?->intro_text ?? null,
                ]);
            } elseif ($penawaran->cover) {
                $c = $penawaran->cover->toArray();
                unset($c['id'], $c['created_at'], $c['updated_at']);
                $c['penawaran_id'] = $new->id;
                $c['logo_path'] = $penawaran->cover->logo_path ?? null; // re-use same file path (read-only reference)
                PenawaranCover::create($c);
            } else {
                $company = \App\Models\Company::find($new->company_id);
                PenawaranCover::create([
                    'penawaran_id' => $new->id,
                    'judul_cover' => 'Dokumen Penawaran',
                    'subjudul' => $new->judul,
                    'perusahaan_nama' => $company?->name ?? 'CV. ARTA SOLUSINDO',
                    'perusahaan_alamat' => $company?->address,
                    'perusahaan_email' => $company?->email,
                    'perusahaan_telp' => $company?->phone,
                    'logo_path' => $company?->logo_path,
                ]);
            }

            // 4. Validity
            if ($penawaran->validity) {
                $v = $penawaran->validity->toArray();
                unset($v['id'], $v['created_at'], $v['updated_at']);
                $v['penawaran_id'] = $new->id;
                PenawaranValidity::create($v);
            } else {
                PenawaranValidity::create([
                    'penawaran_id' => $new->id,
                    'mulai' => now()->toDateString(),
                    'sampai' => now()->addDays(30)->toDateString(),
                    'berlaku_hari' => 30,
                    'keterangan' => 'Penawaran berlaku 30 hari.',
                ]);
            }

            // 5. Items + Details
            foreach ($penawaran->items as $item) {
                $newItem = PenawaranItem::create([
                    'penawaran_id' => $new->id,
                    'product_id' => $item->product_id,
                    'tipe' => $item->tipe,
                    'urutan' => $item->urutan,
                    'judul' => $item->judul,
                    'catatan' => $item->catatan,
                    'qty' => $item->qty,
                    'satuan' => $item->satuan,
                    'subtotal' => $item->subtotal,
                    'markup' => $item->markup,
                    'discount_enabled' => $item->discount_enabled,
                    'discount_type' => $item->discount_type,
                    'discount_value' => $item->discount_value,
                ]);

                foreach ($item->details as $detail) {
                    PenawaranItemDetail::create([
                        'penawaran_item_id' => $newItem->id,
                        'product_detail_id' => $detail->product_detail_id,
                        'urutan' => $detail->urutan,
                        'nama' => $detail->nama,
                        'spesifikasi' => $detail->spesifikasi,
                        'qty' => $detail->qty,
                        'satuan' => $detail->satuan,
                        'harga' => $detail->harga,
                        'subtotal' => $detail->subtotal,
                        'markup' => $detail->markup,
                    ]);
                }
            }

            // 6. Terms (rekursif: copy parent_id mapping)
            $termIdMap = [];
            $rootTerms = $penawaran->terms->whereNull('parent_id')->sortBy('urutan');
            $this->duplicateTerms($new->id, $rootTerms, null, $penawaran->terms, $termIdMap);

            // 7. Signatures
            foreach ($penawaran->signatures as $sig) {
                PenawaranSignature::create([
                    'penawaran_id' => $new->id,
                    'urutan' => $sig->urutan,
                    'nama' => $sig->nama,
                    'jabatan' => $sig->jabatan,
                    'kota' => $sig->kota,
                    'tanggal' => $sig->tanggal,
                    'ttd_path' => $sig->ttd_path, // re-use same file path
                ]);
            }

            // 8. Approval (fresh, ikuti alur yang berlaku)
            $alur = AlurPenawaran::where('berlaku_untuk', 'penawaran')
                ->where('company_id', $new->company_id)
                ->where('status', 'aktif')
                ->with(['langkah' => fn ($q) => $q->orderBy('no_langkah')])
                ->first();

            if (! $alur || $alur->langkah->isEmpty()) {
                throw new \Exception('Alur penawaran aktif belum dibuat');
            }

            $firstStep = $alur->langkah->first()->no_langkah;

            $approval = Approval::create([
                'status' => 'menunggu',
                'current_step' => $firstStep,
                'module' => 'penawaran',
                'ref_id' => $new->id,
            ]);

            foreach ($alur->langkah as $step) {
                $approverId = $step->user_id ?: $new->id_user;
                ApprovalStep::create([
                    'approval_id' => $approval->id,
                    'step_order' => $step->no_langkah,
                    'step_name' => $step->nama_langkah,
                    'user_id' => $step->user_id,
                    'harus_semua' => $step->harus_semua,
                    'status' => 'menunggu',
                    'akses_approve' => [
                        'user_id' => (int) $approverId,
                        'ref_penawaran' => (int) $new->id,
                    ],
                ]);
            }

            $new->update([
                'approval_id' => $approval->id,
                'status' => 'menunggu_approval',
            ]);

            return redirect()->route('penawaran.index')
                ->with('success', 'Penawaran berhasil diduplikasi.');
        });
    }

    /**
     * Rekursif copy terms dengan menjaga parent_id mapping.
     */
    private function duplicateTerms(int $penawaranId, $terms, ?int $newParentId, $allTerms, array &$map): void
    {
        foreach ($terms as $term) {
            $newTerm = PenawaranTerm::create([
                'penawaran_id' => $penawaranId,
                'parent_id' => $newParentId,
                'judul' => $term->judul,
                'isi' => $term->isi,
                'urutan' => $term->urutan,
            ]);
            $map[$term->id] = $newTerm->id;

            $children = $allTerms->where('parent_id', $term->id)->sortBy('urutan');
            if ($children->count()) {
                $this->duplicateTerms($penawaranId, $children, $newTerm->id, $allTerms, $map);
            }
        }
    }

    public function upsertCover(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'judul_cover' => ['nullable', 'string', 'max:255'],
            'subjudul' => ['nullable', 'string', 'max:255'],
            'perusahaan_nama' => ['nullable', 'string', 'max:255'],
            'perusahaan_alamat' => ['nullable', 'string'],
            'perusahaan_email' => ['nullable', 'string', 'max:255'],
            'perusahaan_telp' => ['nullable', 'string', 'max:100'],
            'intro_text' => ['nullable', 'string'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        return DB::transaction(function () use ($payload, $penawaran, $request) {
            $data = $payload;

            if ($request->hasFile('logo')) {
                $path = $request->file('logo')->store('penawaran/logo', 'public');
                $data['logo_path'] = $path;
            }

            PenawaranCover::updateOrCreate(
                ['penawaran_id' => $penawaran->id],
                $data
            );

            $penawaran->update(['date_updated' => now()->timestamp]);

            return redirect()->route('penawaran.show', $penawaran->id);
        });
    }

    public function upsertValidity(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'mulai' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date'],
            'berlaku_hari' => ['nullable', 'integer', 'min:1'],
            'keterangan' => ['nullable', 'string'],
        ]);

        PenawaranValidity::updateOrCreate(
            ['penawaran_id' => $penawaran->id],
            $payload
        );

        $penawaran->update(['date_updated' => now()->timestamp]);

        return redirect()->route('penawaran.show', $penawaran->id);
    }

    public function addBundle(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'qty' => ['nullable', 'numeric', 'min:0.01'],
            'judul' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);
        app(PenyusunPenawaran::class)->tambahItem($penawaran, [
            'bundle_id' => $request->product_id,
            'qty' => $request->qty,
            'judul' => $request->judul,
            'catatan' => $request->catatan,
        ]);

        return response()->json(['message' => 'Bundle berhasil ditambahkan']);
    }

    public function addCustomItem(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'judul' => ['required', 'string', 'max:255'],
            'catatan' => ['nullable', 'string'],
        ]);

        $urutan = $this->nextItemOrder($penawaran->id);

        PenawaranItem::create([
            'penawaran_id' => $penawaran->id,
            'tipe' => 'custom',
            'product_id' => null,
            'urutan' => $urutan,
            'judul' => $payload['judul'],
            'catatan' => $payload['catatan'] ?? null,
            'qty' => 1,
            'satuan' => 'ls',
            'subtotal' => 0,
            'markup' => 1,
        ]);

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Item custom berhasil ditambahkan']);
    }

    public function updateItem(Request $request, Penawaran $penawaran, PenawaranItem $item)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $item->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $rules = [
            'judul' => ['required', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'satuan' => ['nullable', 'string', 'max:50'],
            'markup' => ['nullable', 'numeric', 'min:0.01', 'max:99'],
            'discount_enabled' => ['nullable', 'boolean'],
            'discount_type' => ['nullable', 'string', 'in:percent,fixed'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
        ];

        $payload = $request->validate($rules);

        $update = [
            'judul' => $payload['judul'],
            'catatan' => $payload['catatan'] ?? $item->catatan,
            'qty' => (float) $payload['qty'],
            'satuan' => $payload['satuan'] ?? null,
            'markup' => (float) ($payload['markup'] ?? $item->markup ?? 1),
        ];

        $discountEnabled = (bool) ($request->input('discount_enabled') == 1);
        $update['discount_enabled'] = $discountEnabled;
        if ($discountEnabled) {
            $update['discount_type'] = $payload['discount_type'] ?? 'percent';
            $update['discount_value'] = $payload['discount_value'] ?? 0;
        } else {
            $update['discount_type'] = null;
            $update['discount_value'] = null;
        }

        $item->update($update);

        $this->recalcItemSubtotal($item);
        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Item berhasil diupdate']);
    }

    public function deleteItem(Penawaran $penawaran, PenawaranItem $item)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $item->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $item->delete();
        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Item berhasil dihapus']);
    }

    public function reorderItems(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $ids = $payload['ids'];
        $count = PenawaranItem::where('penawaran_id', $penawaran->id)
            ->whereIn('id', $ids)
            ->count();

        if ($count !== count($ids)) {
            return response()->json(['message' => 'Data item tidak valid.'], 422);
        }

        $n = 1;
        foreach ($ids as $id) {
            PenawaranItem::where('penawaran_id', $penawaran->id)
                ->where('id', $id)
                ->update(['urutan' => $n++]);
        }

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Urutan item diperbarui']);
    }

    public function addItemDetail(Request $request, Penawaran $penawaran, PenawaranItem $item)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $item->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $payload = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'spesifikasi' => ['nullable', 'string'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'satuan' => ['nullable', 'string', 'max:50'],
            'harga' => ['required', 'integer', 'min:0'],
        ]);

        return DB::transaction(function () use ($payload, $penawaran, $item) {
            $urutan = (int) PenawaranItemDetail::where('penawaran_item_id', $item->id)->max('urutan');
            $urutan = $urutan > 0 ? $urutan + 1 : 1;

            $qty = (float) $payload['qty'];
            $harga = (int) $payload['harga'];
            $subtotal = (int) round($qty * $harga);

            PenawaranItemDetail::create([
                'penawaran_item_id' => $item->id,
                'product_detail_id' => null,
                'urutan' => $urutan,
                'nama' => $payload['nama'],
                'spesifikasi' => $payload['spesifikasi'] ?? null,
                'qty' => $qty,
                'satuan' => $payload['satuan'] ?? null,
                'harga' => $harga,
                'subtotal' => $subtotal,
            ]);

            $this->recalcItemSubtotal($item);
            $penawaran->update(['date_updated' => now()->timestamp]);

            return response()->json(['message' => 'Detail item berhasil ditambahkan']);
        });
    }

    public function updateItemDetail(Request $request, Penawaran $penawaran, PenawaranItem $item, PenawaranItemDetail $detail)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $item->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }
        if ((int) $detail->penawaran_item_id !== (int) $item->id) {
            abort(404);
        }

        $payload = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'spesifikasi' => ['nullable', 'string'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'satuan' => ['nullable', 'string', 'max:50'],
            'harga' => ['required', 'integer', 'min:0'],
            'markup' => ['nullable', 'numeric', 'min:0.01', 'max:99'],
        ]);

        return DB::transaction(function () use ($payload, $penawaran, $item, $detail) {
            $qty = (float) $payload['qty'];
            $harga = (int) $payload['harga'];
            $markup = (float) ($payload['markup'] ?? $detail->markup ?? 1);
            if ($markup <= 0) {
                $markup = 1;
            }
            $subtotal = (int) round($qty * $harga * $markup);

            $detail->update([
                'nama' => $payload['nama'],
                'spesifikasi' => $payload['spesifikasi'] ?? null,
                'qty' => $qty,
                'satuan' => $payload['satuan'] ?? null,
                'harga' => $harga,
                'subtotal' => $subtotal,
                'markup' => $markup,
            ]);

            $this->recalcItemSubtotal($item);
            $penawaran->update(['date_updated' => now()->timestamp]);

            return response()->json(['message' => 'Detail item berhasil diupdate']);
        });
    }

    public function deleteItemDetail(Penawaran $penawaran, PenawaranItem $item, PenawaranItemDetail $detail)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $item->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }
        if ((int) $detail->penawaran_item_id !== (int) $item->id) {
            abort(404);
        }

        return DB::transaction(function () use ($penawaran, $item, $detail) {
            $detail->delete();
            $this->recalcItemSubtotal($item);
            $penawaran->update(['date_updated' => now()->timestamp]);

            return response()->json(['message' => 'Detail item berhasil dihapus']);
        });
    }

    public function reorderItemDetails(Request $request, Penawaran $penawaran, PenawaranItem $item)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $item->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $payload = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $ids = $payload['ids'];
        $count = PenawaranItemDetail::where('penawaran_item_id', $item->id)
            ->whereIn('id', $ids)
            ->count();

        if ($count !== count($ids)) {
            return response()->json(['message' => 'Data detail tidak valid.'], 422);
        }

        $n = 1;
        foreach ($ids as $id) {
            PenawaranItemDetail::where('penawaran_item_id', $item->id)
                ->where('id', $id)
                ->update(['urutan' => $n++]);
        }

        $this->recalcItemSubtotal($item);
        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Urutan rincian diperbarui']);
    }

    public function addTerm(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'judul' => ['nullable', 'string', 'max:255'],
            'isi' => ['required', 'string'],
            'parent_id' => ['nullable', 'integer'],
        ]);

        $parentId = $payload['parent_id'] ?? null;

        if ($parentId) {
            $parent = PenawaranTerm::query()
                ->where('id', $parentId)
                ->where('penawaran_id', $penawaran->id)
                ->firstOrFail();

            $parentId = (int) $parent->id;
        }

        $q = PenawaranTerm::query()->where('penawaran_id', $penawaran->id);

        if ($parentId) {
            $q->where('parent_id', $parentId);
        } else {
            $q->whereNull('parent_id');
        }

        $urutan = (int) $q->max('urutan');
        $urutan = $urutan > 0 ? $urutan + 1 : 1;

        PenawaranTerm::create([
            'penawaran_id' => $penawaran->id,
            'parent_id' => $parentId,
            'judul' => $payload['judul'] ?? null,
            'isi' => $payload['isi'],
            'urutan' => $urutan,
        ]);

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Keterangan berhasil ditambahkan']);
    }

    public function updateTerm(Request $request, Penawaran $penawaran, PenawaranTerm $term)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $term->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $payload = $request->validate([
            'judul' => ['nullable', 'string', 'max:255'],
            'isi' => ['required', 'string'],
        ]);

        $term->update([
            'judul' => $payload['judul'] ?? null,
            'isi' => $payload['isi'],
        ]);

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Keterangan berhasil diupdate']);
    }

    public function reorderTerms(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'parent_id' => ['nullable', 'integer'],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $parentId = $payload['parent_id'] ?? null;
        $ids = $payload['ids'];

        $terms = PenawaranTerm::query()
            ->where('penawaran_id', $penawaran->id)
            ->whereIn('id', $ids)
            ->get(['id', 'parent_id']);

        if ($terms->count() !== count($ids)) {
            return response()->json(['message' => 'Data term tidak valid.'], 422);
        }

        foreach ($terms as $t) {
            $p = $t->parent_id ? (int) $t->parent_id : null;
            if ($p !== ($parentId ? (int) $parentId : null)) {
                return response()->json(['message' => 'Term harus dalam parent yang sama.'], 422);
            }
        }

        $n = 1;
        foreach ($ids as $id) {
            PenawaranTerm::where('penawaran_id', $penawaran->id)
                ->where('id', $id)
                ->update(['urutan' => $n++]);
        }

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Urutan keterangan diperbarui']);
    }

    public function deleteTerm(Penawaran $penawaran, PenawaranTerm $term)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $term->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $term->delete();
        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Keterangan berhasil dihapus']);
    }

    public function addSignature(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'jabatan' => ['nullable', 'string', 'max:255'],
            'kota' => ['nullable', 'string', 'max:120'],
            'tanggal' => ['nullable', 'date'],
            'ttd' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        // Get existing signature or create with urutan 1
        $signature = PenawaranSignature::where('penawaran_id', $penawaran->id)->first();

        $data = [
            'nama' => $payload['nama'],
            'jabatan' => $payload['jabatan'] ?? null,
            'kota' => $payload['kota'] ?? null,
            'tanggal' => $payload['tanggal'] ?? null,
        ];

        $ttdLama = null;
        if ($request->hasFile('ttd')) {
            $ttdLama = $signature?->ttd_path;
            $path = $request->file('ttd')->store('penawaran/ttd', 'public');
            $data['ttd_path'] = $path;
        }

        if ($signature) {
            // Update existing signature
            $signature->update($data);
        } else {
            // Create new signature
            $data['penawaran_id'] = $penawaran->id;
            $data['urutan'] = 1;
            PenawaranSignature::create($data);
        }

        TandaTanganDokumen::hapusBerkasJikaTakDipakai($ttdLama);
        $penawaran->update(['date_updated' => now()->timestamp]);

        return redirect()->route('penawaran.show', $penawaran->id)
            ->with('success', 'Tanda tangan Penawaran Harga berhasil disimpan.');
    }

    public function deleteSignature(Penawaran $penawaran, PenawaranSignature $signature)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $signature->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        $signature->delete();
        TandaTanganDokumen::hapusBerkasJikaTakDipakai($signature->ttd_path);
        $penawaran->update(['date_updated' => now()->timestamp]);

        return redirect()->route('penawaran.show', $penawaran->id);
    }

    public function deleteSignatureTtd(Penawaran $penawaran, PenawaranSignature $signature)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $signature->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        if ($signature->ttd_path) {
            $ttdLama = $signature->ttd_path;
            $signature->forceFill(['ttd_path' => null])->save();
            TandaTanganDokumen::hapusBerkasJikaTakDipakai($ttdLama);
            $penawaran->update(['date_updated' => now()->timestamp]);
        }

        return redirect()->route('penawaran.show', $penawaran->id)
            ->with('success', 'File TTD berhasil dihapus.');
    }

    public function addAttachment(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $payload = $request->validate([
            'judul' => ['nullable', 'array'],
            'judul.*' => ['nullable', 'string', 'max:255'],
            'files' => ['required', 'array', 'min:1'],
            'files.*' => ['file', 'mimes:pdf', 'max:10240'],
        ]);

        $files = $request->file('files', []);
        $judulList = $payload['judul'] ?? [];

        $urutan = (int) PenawaranAttachment::where('penawaran_id', $penawaran->id)->max('urutan');
        $urutan = $urutan > 0 ? $urutan + 1 : 1;

        foreach ($files as $idx => $file) {
            if (! $file) {
                continue;
            }

            $path = $file->store('penawaran/lampiran', 'public');
            $judul = trim((string) ($judulList[$idx] ?? ''));

            PenawaranAttachment::create([
                'penawaran_id' => $penawaran->id,
                'urutan' => $urutan,
                'judul' => $judul !== '' ? $judul : $file->getClientOriginalName(),
                'file_path' => $path,
                'mime' => $file->getClientMimeType(),
                'size' => $file->getSize(),
            ]);

            $urutan++;
        }

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Lampiran berhasil ditambahkan']);
    }

    public function deleteAttachment(Penawaran $penawaran, PenawaranAttachment $attachment)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        if ((int) $attachment->penawaran_id !== (int) $penawaran->id) {
            abort(404);
        }

        Storage::disk('public')->delete($attachment->file_path);
        $attachment->delete();

        $penawaran->update(['date_updated' => now()->timestamp]);

        return response()->json(['message' => 'Lampiran berhasil dihapus']);
    }

    public function downloadPdf(Request $request, string $penawaran)
    {
        $penawaran = $this->resolvePenawaranPdfRouteKey($penawaran);

        $this->ensurePenawaranViewAccess($penawaran);

        // URL export Penawaran lama mungkin masih tersimpan di bookmark atau
        // riwayat browser. Paksa dokumen permohonan memakai template khususnya.
        // Usulan internal tetap dicetak dengan template Penawaran umum.
        $requestQuotation = $penawaran->usulan()->first();
        if ($requestQuotation && $requestQuotation->belongsToPenawaranHarga()) {
            return redirect()->route('penawaran-harga.quotation.pdf', $requestQuotation);
        }

        // mode=pricelist        : harga tampil per detail item, tanpa ringkasan total.
        // mode=pricelist_total  : layout pricelist yang sama, tapi ringkasan total tetap
        //                         dicetak di bagian paling bawah tabel item.
        // mode=pricelist_volume : harga seperti pricelist_total (per detail + ringkasan total),
        //                         tapi kolom volume/satuan memakai isi mode full.
        $mode = (string) $request->query('mode', '');
        $pricelistMode = in_array($mode, ['pricelist', 'pricelist_total', 'pricelist_volume'], true);
        $showTotalSummary = $mode !== 'pricelist';
        $volumeLikeFull = $mode === 'pricelist_volume';
        // terbilang=0 menyembunyikan baris "Terbilang" di bawah ringkasan total; tanpa
        // parameter ini baris itu tampil.
        $showTerbilang = $request->boolean('terbilang', true);

        $penawaran->load([
            'docNumber',
            'cover',
            'company',
            'validity',
            'terms' => function ($q) {
                $q->orderBy('parent_id')
                    ->orderBy('urutan')
                    ->orderBy('id');
            },
            'user.roles',
            'signatures',
            'attachments',
            'items.details',
        ]);
        $docNo = $penawaran->docNumber?->doc_no ?? ('PNW-'.str_pad((string) $penawaran->id, 6, '0', STR_PAD_LEFT));

        $total = 0;
        foreach ($penawaran->items as $it) {
            $total += (int) $it->subtotal;
        }

        $kop = $this->buildPenawaranKop($penawaran);
        $dompdfPaths = $this->prepareDompdfWritablePaths();

        $pdf = Pdf::loadView('documents.penawaran_full', [
            'penawaran' => $penawaran,
            'docNo' => $docNo,
            'total' => $total,
            'kop' => $kop,
            'pricelistMode' => $pricelistMode,
            'showTotalSummary' => $showTotalSummary,
            'volumeLikeFull' => $volumeLikeFull,
            'showTerbilang' => $showTerbilang,
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', true)
            ->setOption('fontDir', $dompdfPaths['fontDir'])
            ->setOption('fontCache', $dompdfPaths['fontCache'])
            ->setOption('tempDir', $dompdfPaths['tempDir']);
        $filename = str_replace(['/', '\\'], '-', $penawaran->judul).'.pdf';

        $attachmentPaths = [];
        foreach ($penawaran->attachments as $attachment) {
            $fullPath = $this->resolvePublicDiskPath($attachment->file_path);
            if (! $fullPath) {
                Log::warning('Lampiran penawaran tidak ditemukan saat generate PDF', [
                    'penawaran_id' => $penawaran->id,
                    'attachment_id' => $attachment->id,
                    'file_path' => $attachment->file_path,
                ]);

                continue;
            }
            $mime = strtolower((string) $attachment->mime);
            $isPdf = str_contains($mime, 'pdf') || strtolower(pathinfo($fullPath, PATHINFO_EXTENSION)) === 'pdf';
            if ($isPdf) {
                $attachmentPaths[] = $fullPath;
            }
        }

        // Suket PP 55 (PPh Final UMKM) hanya milik CV. Arta Solusindo (code "AS").
        // Perusahaan penerbit lain (mis. PT Arta Teknologi Comunindo) tidak memperoleh
        // fasilitas ini, jadi lampiran Suket tidak disertakan ke PDF penawaran mereka.
        if (strtoupper((string) ($penawaran->company?->code ?? '')) === 'AS') {
            $suketPp55Path = base_path(self::SUKET_PP_55_ATTACHMENT);
            if (is_file($suketPp55Path)) {
                $attachmentPaths[] = $suketPp55Path;
            } else {
                Log::warning('Suket PP 55 penawaran tidak ditemukan saat generate PDF', [
                    'penawaran_id' => $penawaran->id,
                    'file_path' => self::SUKET_PP_55_ATTACHMENT,
                ]);
            }
        }

        if (! $attachmentPaths) {
            return $pdf->stream($filename);
        }

        $tmpMain = $this->makeTempPdfPath('penawaran_');
        if ($tmpMain === false) {
            Log::warning('Gagal membuat file temporary untuk merge lampiran penawaran', [
                'penawaran_id' => $penawaran->id,
            ]);

            return $pdf->stream($filename);
        }
        $tempFiles = [$tmpMain];
        try {
            file_put_contents($tmpMain, $pdf->output());
            $filesToMerge = array_merge([$tmpMain], $attachmentPaths);

            $merged = new Fpdi;
            foreach ($filesToMerge as $index => $filePath) {
                $sourcePath = $filePath;
                try {
                    $pageCount = $merged->setSourceFile($sourcePath);
                } catch (\Throwable $sourceError) {
                    if ($index === 0) {
                        throw $sourceError;
                    }

                    // The free FPDI parser cannot read compressed PDFs
                    // (PDF 1.5+ object/xref streams) used by most brochures.
                    // Normalize the attachment to PDF 1.4 and retry once.
                    $normalized = $this->normalizePdfForFpdi($filePath);
                    if ($normalized === null) {
                        Log::warning('Lampiran penawaran gagal digabung ke PDF', [
                            'penawaran_id' => $penawaran->id,
                            'file_path' => $filePath,
                            'error' => $sourceError->getMessage(),
                        ]);

                        continue;
                    }

                    $tempFiles[] = $normalized;
                    try {
                        $pageCount = $merged->setSourceFile($normalized);
                        $sourcePath = $normalized;
                    } catch (\Throwable $normalizedError) {
                        Log::warning('Lampiran penawaran gagal digabung ke PDF', [
                            'penawaran_id' => $penawaran->id,
                            'file_path' => $filePath,
                            'error' => $normalizedError->getMessage(),
                        ]);

                        continue;
                    }
                }

                try {
                    for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                        $tpl = $merged->importPage($pageNo);
                        $size = $merged->getTemplateSize($tpl);
                        $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                        $merged->useTemplate($tpl);
                    }
                } catch (\Throwable $importError) {
                    if ($index === 0) {
                        throw $importError;
                    }

                    Log::warning('Lampiran penawaran gagal digabung ke PDF', [
                        'penawaran_id' => $penawaran->id,
                        'file_path' => $sourcePath,
                        'error' => $importError->getMessage(),
                    ]);
                }
            }

            $content = $merged->Output('S');

            return response($content, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ]);
        } catch (\Throwable $e) {
            report($e);

            return $pdf->stream($filename);
        } finally {
            foreach ($tempFiles as $tempFile) {
                if (is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }
        }
    }

    private function resolvePenawaranPdfRouteKey(string $routeKey): Penawaran
    {
        if (ctype_digit($routeKey)) {
            return Penawaran::findOrFail((int) $routeKey);
        }

        $docNo = str_replace('-', '/', $routeKey);

        $penawaran = Penawaran::whereHas('docNumber', fn ($query) => $query->where('doc_no', $docNo))
            ->first();

        if ($penawaran) {
            return $penawaran;
        }

        $penawaran = Penawaran::with('docNumber')
            ->whereHas('docNumber')
            ->get()
            ->first(fn (Penawaran $row) => $row->pdfRouteKey() === $routeKey);

        if ($penawaran) {
            return $penawaran;
        }

        abort(404);
    }

    private function prepareDompdfWritablePaths(): array
    {
        $basePath = storage_path('framework/dompdf');
        $paths = [
            'fontDir' => $basePath.DIRECTORY_SEPARATOR.'fonts',
            'fontCache' => $basePath.DIRECTORY_SEPARATOR.'fonts',
            'tempDir' => $basePath.DIRECTORY_SEPARATOR.'temp',
        ];

        foreach (array_unique($paths) as $path) {
            if (! is_dir($path)) {
                @mkdir($path, 0775, true);
            }
        }

        return $paths;
    }

    /**
     * Rewrite a PDF the free FPDI parser cannot read (e.g. compressed PDF 1.5+
     * brochures) into a flat PDF 1.4 using qpdf or Ghostscript when available.
     * Returns the path to a temporary normalized file, or null if no tool
     * succeeded.
     */
    private function normalizePdfForFpdi(string $sourcePath): ?string
    {
        $target = $this->makeTempPdfPath('penawaran_norm_');
        if ($target === false) {
            return null;
        }

        foreach ($this->pdfNormalizerCommands($sourcePath, $target) as $command) {
            try {
                $process = new Process($command);
                $process->setTimeout(30);
                $process->run();
            } catch (\Throwable $e) {
                continue;
            }

            if ($process->isSuccessful() && is_file($target) && filesize($target) > 0) {
                return $target;
            }
        }

        if (is_file($target)) {
            @unlink($target);
        }

        return null;
    }

    /**
     * Candidate normalizer commands, qpdf first (lossless, preserves the
     * brochure exactly) then Ghostscript (heavier, re-renders) as a fallback.
     */
    private function pdfNormalizerCommands(string $source, string $target): array
    {
        $commands = [];

        foreach ($this->locateBinaries(['qpdf']) as $qpdf) {
            $commands[] = [$qpdf, '--object-streams=disable', $source, $target];
        }

        foreach ($this->locateBinaries(['gs', 'gswin64c', 'gswin32c']) as $gs) {
            $commands[] = [
                $gs,
                '-q',
                '-dNOPAUSE',
                '-dBATCH',
                '-dSAFER',
                '-sDEVICE=pdfwrite',
                '-dCompatibilityLevel=1.4',
                '-sOutputFile='.$target,
                $source,
            ];
        }

        return $commands;
    }

    /**
     * Resolve executables by checking common install directories first, then
     * falling back to the bare name so the OS PATH can resolve it.
     */
    private function locateBinaries(array $names): array
    {
        $dirs = ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin', '/bin'];
        $found = [];

        foreach ($names as $name) {
            foreach ($dirs as $dir) {
                $path = $dir.'/'.$name;
                if (is_file($path) && is_executable($path)) {
                    $found[] = $path;
                }
            }
            $found[] = $name;
        }

        return array_values(array_unique($found));
    }

    private function resolvePublicDiskPath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $cleanPath = ltrim((string) $path, '/');
        $normalizedPath = preg_replace('#^(public|storage)/#', '', $cleanPath);

        $candidates = array_values(array_unique(array_filter([
            $cleanPath,
            $normalizedPath,
        ], fn ($v) => is_string($v) && $v !== '')));

        $disk = Storage::disk('public');
        foreach ($candidates as $candidate) {
            if ($disk->exists($candidate)) {
                try {
                    $resolved = $disk->path($candidate);
                    if (is_file($resolved)) {
                        return $resolved;
                    }
                } catch (\Throwable) {
                    // fallback ke path fisik manual
                }
            }

            $storageFile = storage_path('app/public/'.$candidate);
            if (is_file($storageFile)) {
                return $storageFile;
            }

            $publicFile = public_path('storage/'.$candidate);
            if (is_file($publicFile)) {
                return $publicFile;
            }
        }

        return null;
    }

    private function makeTempPdfPath(string $prefix): string|false
    {
        $tmpDir = storage_path('framework/tmp');
        if (! is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }

        if (! is_dir($tmpDir) || ! is_writable($tmpDir)) {
            return tempnam(sys_get_temp_dir(), $prefix);
        }

        return tempnam($tmpDir, $prefix);
    }

    private function toRoman(int $month): string
    {
        return [
            1 => 'I',
            2 => 'II',
            3 => 'III',
            4 => 'IV',
            5 => 'V',
            6 => 'VI',
            7 => 'VII',
            8 => 'VIII',
            9 => 'IX',
            10 => 'X',
            11 => 'XI',
            12 => 'XII',
        ][$month];
    }

    private function ensurePenawaranViewAccess(Penawaran $penawaran, $user = null): void
    {
        $user ??= auth()->user();
        $userId = (int) ($user?->id ?? 0);

        // Penawaran dari permohonan harga yang ditujukan ke orang lain tidak untuk user ini.
        if ($user && $penawaran->isDirectedToOtherUser($user, $this->currentCompanyId($user))) {
            abort(403);
        }

        if ($this->isSuperadmin($user) || $user?->hasPermission('view-all-penawaran')) {
            return;
        }

        if ($userId > 0 && (int) $penawaran->id_user === $userId) {
            return;
        }

        $companyId = $this->currentCompanyId($user);

        if (! $penawaran->isVisibleToCompany($companyId)) {
            abort(403);
        }

        if ($companyId && (int) $penawaran->company_id !== (int) $companyId && $penawaran->isVisibleToCompany($companyId)) {
            return;
        }

        if ((int) $penawaran->id_user !== (int) $user->id) {
            abort(403);
        }
    }

    private function ensurePenawaranEditAccess(Penawaran $penawaran, $user = null): void
    {
        $user ??= auth()->user();

        if ($this->isSuperadmin($user) || $user->hasRole('admin')) {
            return;
        }

        if ((int) $penawaran->id_user === (int) $user->id) {
            return;
        }

        abort(403);
    }

    private function ensurePenawaranDestructiveAccess(Penawaran $penawaran, $user = null): void
    {
        $user ??= auth()->user();

        $this->ensureCompanyAccess($penawaran, 'company_id', $user);

        if ($this->isSuperadmin($user) || $user->hasRole('admin')) {
            return;
        }

        if ((int) $penawaran->id_user !== (int) $user->id) {
            abort(403);
        }
    }

    private function buildPenawaranKop(Penawaran $penawaran): array
    {
        $cover = $penawaran->cover;
        $company = $penawaran->company ?? $penawaran->user?->company;

        $logo = $company?->logoFullPath()
            ?: $this->resolvePublicDiskPath($cover?->logo_path)
            ?: public_path('images/logo_arsol.png');
        $fallbackStamp = match (strtoupper((string) $company?->code)) {
            'AS', 'ARSOL' => public_path('images/cap_arsol.png'),
            default => null,
        };
        $stamp = $company?->stampFullPath()
            ?: ($fallbackStamp && is_file($fallbackStamp) ? $fallbackStamp : null);

        return [
            'logo' => $logo,
            'stamp' => $stamp,
            'nama' => $company?->name ?: ($cover?->perusahaan_nama ?: 'CV. ARTA SOLUSINDO'),
            'alamat' => $company?->address ?: ($cover?->perusahaan_alamat ?: 'Juwangen RT 10 RW 02 Purwomartani, Kalasan, Sleman, Daerah Istimewa Yogyakarta 55571'),
            'telp' => $company?->phone ?: ($cover?->perusahaan_telp ?: '(0274) 5044026 / 085727868505'),
            'email' => $company?->email ?: ($cover?->perusahaan_email ?: 'cv.artasolusindo@gmail.com'),
        ];
    }

    public function upsertKeterangan(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $data = $request->validate([
            'instansi_tujuan' => 'nullable|string|max:255',
            'nama_pekerjaan' => 'nullable|string|max:255',
            'lokasi_pekerjaan' => 'nullable|string|max:255',
            'tanggal_penawaran' => 'nullable|date',
        ]);

        $penawaran->update($data);

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json(['message' => 'Keterangan penawaran disimpan']);
        }

        return response()->json(['message' => 'Keterangan penawaran disimpan']);
    }

    private function recalcItemSubtotal($item): void
    {
        $item->load('details');
        $item->subtotal = $item->calcSubtotal();
        $item->save();
    }

    private function nextItemOrder(int $penawaranId): int
    {
        $max = (int) PenawaranItem::where('penawaran_id', $penawaranId)->max('urutan');

        return $max > 0 ? $max + 1 : 1;
    }

    public function upsertPricing(Request $request, Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);

        $data = $request->validate([
            'discount_enabled' => 'nullable|boolean',
            'discount_type' => 'nullable|string|in:percent,fixed',
            'discount_value' => 'nullable|numeric|min:0',
            'tax_enabled' => 'nullable|boolean',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $discountEnabled = (bool) ($request->input('discount_enabled') == 1);
        $taxEnabled = (bool) ($request->input('tax_enabled') == 1);

        $penawaran->discount_enabled = $discountEnabled;

        if ($discountEnabled) {
            $penawaran->discount_type = $data['discount_type'] ?? 'percent';
            $penawaran->discount_value = $data['discount_value'] ?? 0;
        } else {
            $penawaran->discount_type = null;
            $penawaran->discount_value = null;
        }

        $penawaran->tax_enabled = $taxEnabled;

        if ($taxEnabled) {
            $penawaran->tax_rate = $data['tax_rate'] ?? 11;
        } else {
            $penawaran->tax_rate = null;
        }

        $penawaran->save();

        return response()->json(['message' => 'Diskon & pajak tersimpan']);
    }

    public function submitApproval($id)
    {
        $penawaran = Penawaran::findOrFail($id);
        $this->ensurePenawaranEditAccess($penawaran);

        $alur = AlurPenawaran::where('company_id', $penawaran->company_id)
            ->where('status', 'aktif')
            ->first();

        $approval = Approval::create([
            'module' => 'penawaran',
            'ref_id' => $penawaran->id,
            'status' => 'menunggu',
            'current_step' => 1,
        ]);

        foreach ($alur->langkah()->orderBy('urutan')->get() as $step) {
            ApprovalStep::create([
                'approval_id' => $approval->id,
                'step_order' => $step->urutan,
                'step_name' => $step->nama_langkah,
                'role_slug' => $step->role_slug,
            ]);
        }

        $penawaran->approval_id = $approval->id;
        $penawaran->status = 'diajukan';
        $penawaran->save();

        return back();
    }

    public function deletedList()
    {
        $deleted = PenghapusanPenawaran::with(['penawaran', 'user', 'dibuat'])
            ->when(
                ! $this->isSuperadmin(),
                fn ($query) => $query->whereHas('penawaran', fn ($penawaranQuery) => $penawaranQuery->visibleToCompany($this->currentCompanyId()))
            )
            ->latest()
            ->paginate(15);

        return view('penawaran.deleted_list', compact('deleted'));
    }

    public function requestDelete(Penawaran $penawaran)
    {
        $this->ensurePenawaranDestructiveAccess($penawaran);

        if ($penawaran->status === 'menunggu_penghapusan') {
            return back()->with('error', 'Penghapusan sudah diajukan.');
        }

        DB::transaction(function () use ($penawaran) {

            $alur = AlurPenawaran::where('berlaku_untuk', 'penghapusan')
                ->where('company_id', $penawaran->company_id)
                ->where('status', 'aktif')
                ->with(['langkah' => fn ($q) => $q->orderBy('no_langkah')])
                ->first();

            if (! $alur || $alur->langkah->isEmpty()) {
                throw new \Exception('Alur approval penghapusan belum dibuat.');
            }

            $firstStep = $alur->langkah->first()->no_langkah;

            // 🔥 Buat approval khusus penghapusan
            $approval = Approval::create([
                'module' => 'penghapusan',
                'ref_id' => $penawaran->id,
                'status' => 'menunggu',
                'current_step' => $firstStep,
            ]);

            foreach ($alur->langkah as $step) {
                ApprovalStep::create([
                    'approval_id' => $approval->id,
                    'step_order' => $step->no_langkah,
                    'step_name' => $step->nama_langkah,
                    'status' => 'menunggu',
                    'akses_approve' => [
                        'user_id' => (int) $step->user_id,
                    ],
                ]);
            }

            // ⬇️ Status penawaran mengikuti jenis approval
            $penawaran->update([
                'status' => 'menunggu_penghapusan',
                'approval_id' => $approval->id,
            ]);
        });

        return back()->with('success', 'Penghapusan diajukan dan menunggu persetujuan.');
    }

    public function toggleGoal(Penawaran $penawaran)
    {
        $this->ensurePenawaranEditAccess($penawaran);
        $penawaran->is_goal = ! $penawaran->is_goal;
        $penawaran->goal_at = $penawaran->is_goal ? now() : null;
        $penawaran->save();

        $msg = $penawaran->is_goal
            ? 'Penawaran ditandai sebagai Goal / Project.'
            : 'Status Goal / Project dicabut.';

        return back()->with('success', $msg);
    }

    /**
     * Excel berisi daftar item satu penawaran: volume, satuan, harga satuan, diskon dan
     * total per item, catatan, rincian (detail) di bawah tiap item dengan qty, satuan,
     * harga, dan subtotalnya, lalu ringkasan totalnya.
     * Angka rincian memakai hitungan PDF mode Pricelist + Total, yaitu sudah termasuk
     * markup, jadi jumlah rincian sama dengan harga satuan item. Harga dasar mentah dan
     * markup tidak pernah dikeluarkan.
     */
    public function downloadItemsExcel(string $penawaran)
    {
        $penawaran = $this->resolvePenawaranPdfRouteKey($penawaran);

        $this->ensurePenawaranViewAccess($penawaran);

        $penawaran->load(['docNumber', 'pic', 'items.details']);

        $docNo = $penawaran->docNumber?->doc_no ?? ('PNW-'.str_pad((string) $penawaran->id, 6, '0', STR_PAD_LEFT));
        $instansi = $penawaran->pic?->instansi ?? $penawaran->instansi_tujuan ?? '-';

        $hasItemDiscount = $penawaran->items->contains(
            fn ($item) => $item->discount_enabled && (int) $item->calcDiscountAmount() > 0,
        );
        $columnCount = $hasItemDiscount ? 7 : 6;
        $percent = fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',').'%';

        // ── Gaya ──
        $th = ['bold' => true, 'color' => 'FFFFFF', 'fill' => '1E293B', 'border' => true, 'align' => 'center', 'valign' => 'center', 'wrap' => true];
        $itemText = ['border' => true, 'wrap' => true, 'bold' => true, 'fill' => 'F1F5F9'];
        $itemCenter = ['border' => true, 'align' => 'center', 'bold' => true, 'fill' => 'F1F5F9'];
        $itemMoney = ['border' => true, 'align' => 'right', 'fmt' => 'money', 'bold' => true, 'fill' => 'F1F5F9'];
        $noteText = ['border' => true, 'wrap' => true, 'italic' => true, 'color' => '64748B'];
        $detailText = ['border' => true, 'wrap' => true, 'color' => '64748B'];
        $detailCenter = ['border' => true, 'align' => 'center', 'color' => '64748B'];
        $detailMoney = ['border' => true, 'align' => 'right', 'fmt' => 'money', 'color' => '64748B'];
        $blank = ['border' => true];
        $sumLabel = ['border' => true, 'bold' => true, 'align' => 'right'];
        $sumMoney = ['border' => true, 'bold' => true, 'align' => 'right', 'fmt' => 'money'];
        $infoLine = fn (string $text): array => ['v' => $text, 's' => ['wrap' => true, 'valign' => 'center'], 'span' => $columnCount];
        // Sel gabungan tidak ikut menyesuaikan tinggi baris, jadi tingginya diperkirakan.
        $infoHeight = fn (string $text): float => max(1, (int) ceil(mb_strlen($text) / 110)) * 16.0;

        $sheet = new XlsxWriter('Daftar Item');
        $sheet->setColumnWidths($hasItemDiscount ? [6, 58, 10, 10, 18, 18, 18] : [6, 58, 10, 10, 18, 18]);

        $sheet->addRow([['v' => 'Daftar Item Penawaran', 's' => ['bold' => true, 'size' => 14], 'span' => $columnCount]], 24.0);
        $info = [
            'No. Dokumen : '.$docNo,
            'Judul : '.($penawaran->judul ?: '-'),
            'Instansi / Klien : '.$instansi,
            'Tanggal Penawaran : '.($penawaran->tanggal_penawaran?->format('d/m/Y') ?? '-'),
        ];
        foreach ($info as $line) {
            $sheet->addRow([$infoLine($line)], $infoHeight($line));
        }
        $sheet->addRow();

        // ── Tabel item ──
        $header = [
            ['v' => 'No', 's' => $th], ['v' => 'Item', 's' => $th], ['v' => 'Volume', 's' => $th],
            ['v' => 'Satuan', 's' => $th], ['v' => 'Harga Satuan (Rp)', 's' => $th],
        ];
        if ($hasItemDiscount) {
            $header[] = ['v' => 'Diskon (Rp)', 's' => $th];
        }
        $header[] = ['v' => 'Total (Rp)', 's' => $th];
        $headerRow = $sheet->addRow($header, 32.0);
        $sheet->freezeRows($headerRow);

        $detailLabel = function (int $index): string {
            $label = '';
            $number = $index + 1;
            while ($number > 0) {
                $number--;
                $label = chr(97 + ($number % 26)).$label;
                $number = intdiv($number, 26);
            }

            return $label;
        };
        // Baris pendamping item (catatan, detail) tidak punya angka: kolom angkanya kosong tapi tetap bergaris.
        $fillerCells = fn (): array => array_fill(0, $columnCount - 2, ['v' => null, 's' => $blank]);

        foreach ($penawaran->items as $i => $item) {
            $row = [
                ['v' => $i + 1, 's' => $itemCenter],
                ['v' => (string) $item->judul, 's' => $itemText],
                ['v' => $item->resolvedQty(), 's' => $itemCenter],
                ['v' => (string) ($item->satuan ?: 'ls'), 's' => $itemCenter],
                ['v' => $item->calcUnitSubtotal(), 's' => $itemMoney],
            ];
            if ($hasItemDiscount) {
                $row[] = ['v' => (int) $item->calcDiscountAmount(), 's' => $itemMoney];
            }
            $row[] = ['v' => $item->calcSubtotal(), 's' => $itemMoney];
            $sheet->addRow($row);

            if (! empty($item->catatan)) {
                $sheet->addRow([['v' => null, 's' => $blank], ['v' => (string) $item->catatan, 's' => $noteText], ...$fillerCells()]);
            }

            $itemMarkup = $item->resolvedMarkup();
            foreach ($item->details as $di => $detail) {
                $text = $detailLabel($di).'. '.$detail->nama
                    .(! empty($detail->spesifikasi) ? ' - '.$detail->spesifikasi : '');

                // Sama dengan PDF Pricelist + Total: harga rincian sudah termasuk markup detail
                // dan markup item. Rincian tanpa harga dibiarkan kosong.
                $detailPrice = (int) round($detail->calcUnitPrice() * $itemMarkup);
                $detailSubtotal = (int) round($detail->calcSubtotal() * $itemMarkup);
                $hasAmount = $detailPrice > 0 || $detailSubtotal > 0;
                $detailQty = (float) ($detail->qty ?? 0);
                $showQty = $hasAmount && $detailQty > 0;

                $row = [
                    ['v' => null, 's' => $blank],
                    ['v' => $text, 's' => $detailText],
                    ['v' => $showQty ? $detailQty : null, 's' => $detailCenter],
                    ['v' => $showQty && $detail->satuan ? (string) $detail->satuan : null, 's' => $detailCenter],
                    ['v' => $hasAmount ? $detailPrice : null, 's' => $detailMoney],
                ];
                if ($hasItemDiscount) {
                    $row[] = ['v' => null, 's' => $blank];
                }
                $row[] = ['v' => $hasAmount ? $detailSubtotal : null, 's' => $detailMoney];
                $sheet->addRow($row);
            }
        }

        // ── Ringkasan total (sama dengan PDF mode Full) ──
        $itemsSubtotal = $penawaran->calcItemsSubtotal();
        $grossItems = (int) $penawaran->items->sum(fn ($item) => $item->calcRawSubtotal());
        $itemDiscountTotal = (int) $penawaran->items->sum(fn ($item) => $item->calcDiscountAmount());
        $globalDiscount = $penawaran->calcDiscountAmount();
        $hasGlobalDiscount = $penawaran->discount_enabled && $globalDiscount > 0;
        $hasAnyDiscount = $itemDiscountTotal > 0 || $hasGlobalDiscount;
        $dpp = $penawaran->calcDppTotal();
        $taxAmount = $penawaran->calcTaxAmount();
        $taxEnabled = (bool) $penawaran->tax_enabled;

        $summary = [];
        if ($hasAnyDiscount) {
            $summary[] = ['Harga Sebelum Diskon', $grossItems];
            if ($itemDiscountTotal > 0) {
                $summary[] = ['Diskon Item', $itemDiscountTotal];
            }
            if ($hasGlobalDiscount) {
                $globalLabel = ($itemDiscountTotal > 0 ? 'Diskon Tambahan' : 'Diskon')
                    .(($penawaran->discount_type ?? 'percent') === 'percent' ? ' ('.$percent($penawaran->discount_value).')' : '');
                $summary[] = [$globalLabel, $globalDiscount];
            }
            $summary[] = [$taxEnabled ? 'Harga Sebelum Pajak' : 'Harga Setelah Diskon (belum termasuk PPN)', $dpp];
        } else {
            $summary[] = [$taxEnabled ? 'Harga' : 'Harga belum termasuk PPN', $itemsSubtotal];
        }
        if ($taxEnabled && $taxAmount > 0) {
            $summary[] = ['Pajak ('.$percent($penawaran->tax_rate ?? 11).')', $taxAmount];
        }
        if ($taxEnabled) {
            $summary[] = ['Total Harga', $penawaran->calcGrandTotal()];
        }

        $sheet->addRow();
        foreach ($summary as [$label, $amount]) {
            $sheet->addRow([
                ['v' => $label, 's' => $sumLabel, 'span' => $columnCount - 1],
                ['v' => (int) $amount, 's' => $sumMoney],
            ]);
        }

        $base = trim((string) preg_replace('/[\\\\\/:*?"<>|\r\n]+/', '-', (string) $penawaran->judul));
        $filename = ($base !== '' ? $base : preg_replace('/[\\\\\/:*?"<>|]+/', '-', $docNo)).'.xlsx';
        $content = $sheet->toString();

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // ───────────────────────────────────────────────────────────────────────
    // EXPORT EXCEL
    // ───────────────────────────────────────────────────────────────────────
    public function exportExcel(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $user = auth()->user();
        $canViewAll = $this->canViewAllPenawaran($user);
        $companyId = $this->currentCompanyId($user);
        $companyFilterId = $this->resolvePenawaranCompanyFilterId($request, $canViewAll);

        $dateFrom = $request->filled('date_from') ? $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? $request->query('date_to') : null;

        $rows = Penawaran::query()
            ->with(['docNumber', 'approval', 'pic', 'items.details', 'user'])
            ->leftJoin('doc_numbers as dn', 'dn.id', '=', 'penawaran.doc_number_id')
            ->whereDoesntHave('usulan', fn ($query) => $query->penawaranHarga())
            ->tap(fn ($query) => $this->applyPenawaranListAccess($query, $user, $canViewAll, $companyId, $companyFilterId))
            ->when($q !== '', function ($query) use ($q) {
                $tokens = array_filter(array_map('trim', explode(' ', $q)));
                foreach ($tokens as $token) {
                    $query->where(function ($qq) use ($token) {
                        $qq->where('judul', 'like', "%{$token}%")
                            ->orWhere('instansi_tujuan', 'like', "%{$token}%")
                            ->orWhereHas('docNumber', fn ($qd) => $qd->where('doc_no', 'like', "%{$token}%"));
                    });
                }
            })
            ->when($dateFrom, fn ($query) => $query->where('penawaran.updated_at', '>=', $dateFrom.' 00:00:00'))
            ->when($dateTo, fn ($query) => $query->where('penawaran.updated_at', '<=', $dateTo.' 23:59:59'))
            ->tap(fn ($query) => $this->applyPenawaranDocNumberOrdering($query, $companyId, $companyFilterId))
            ->select('penawaran.*')
            ->get();

        // ── Helpers kalkulasi harga (sama dengan di index) ──
        $calcGrandTotal = fn ($penawaran): int => $penawaran->calcGrandTotal();

        // ── Tentukan label status ──
        $statusLabel = function ($pnw): string {
            $ap = $pnw->approval;
            if (! $ap) {
                return 'Draft';
            }
            $s = $ap->status ?? '';
            $m = $ap->module ?? '';
            if ($s === 'menunggu' && $m === 'penawaran') {
                return 'Menunggu Approval (Step '.$ap->current_step.')';
            }
            if ($s === 'disetujui' && $m === 'penawaran') {
                return 'Disetujui';
            }
            if ($s === 'ditolak' && $m === 'penawaran') {
                return 'Ditolak';
            }
            if ($s === 'menunggu' && $m === 'penghapusan') {
                return 'Menunggu Penghapusan (Step '.$ap->current_step.')';
            }
            if ($s === 'disetujui' && $m === 'penghapusan') {
                return 'Disetujui Dihapus';
            }
            if ($s === 'dihapus') {
                return 'Dihapus';
            }

            return 'Draft';
        };

        // ── Build rows ──
        $exportRows = [];
        $no = 1;
        foreach ($rows as $pnw) {
            // Skip yang dihapus / penghapusan
            if ($pnw->approval?->status === 'dihapus' || $pnw->approval?->module === 'penghapusan') {
                continue;
            }
            $docNo = $pnw->docNumber?->doc_no ?? ('PNW-'.str_pad($pnw->id, 6, '0', STR_PAD_LEFT));
            $picName = trim(($pnw->pic?->honorific ? $pnw->pic->honorific.' ' : '').($pnw->pic?->nama ?? '-'));
            $instansi = $pnw->pic?->instansi ?? $pnw->instansi_tujuan ?? '-';
            $grand = $calcGrandTotal($pnw);
            $status = $statusLabel($pnw);
            $isGoal = $pnw->is_goal ? 'Ya' : 'Tidak';
            $goalAt = $pnw->goal_at ? $pnw->goal_at->format('d/m/Y H:i') : '-';
            $dibuatOleh = $pnw->user?->name ?? '-';
            $tglUpdate = $pnw->updated_at?->format('d/m/Y H:i') ?? '-';
            $tglPenawaran = $pnw->tanggal_penawaran?->format('d/m/Y') ?? '-';

            $exportRows[] = [
                $no++,
                $docNo,
                $pnw->judul ?? '-',
                $picName,
                $instansi,
                $tglPenawaran,
                $grand,
                $status,
                $isGoal,
                $goalAt,
                $dibuatOleh,
                $tglUpdate,
            ];
        }

        // ── Generate XLSX menggunakan XML SpreadsheetML ──
        $filename = 'data-penawaran-'.now()->format('Ymd-His').'.xlsx';

        $headers = [
            'No', 'No. Dokumen', 'Judul Penawaran', 'PIC', 'Instansi/Klien',
            'Tgl. Penawaran', 'Total Nilai (Rp)', 'Status Approval',
            'Goal', 'Tanggal Goal', 'Dibuat Oleh', 'Terakhir Update',
        ];

        return response()->streamDownload(function () use ($headers, $exportRows) {
            $this->writeXlsx($headers, $exportRows);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function updateVisibility(Request $request, Penawaran $penawaran)
    {
        abort_unless($this->isSuperadmin($request->user()), 403);

        $payload = $request->validate([
            'company_ids' => ['nullable', 'array'],
            'company_ids.*' => ['integer', 'exists:companies,id'],
        ]);

        $companyIds = collect($payload['company_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $id !== (int) $penawaran->company_id)
            ->unique()
            ->values()
            ->all();

        $penawaran->sharedCompanies()->sync($companyIds);

        return back()->with('success', 'Visibility penawaran diperbarui.');
    }

    /**
     * Generate a minimal valid XLSX (Office Open XML) file via ZipArchive.
     */
    private function writeXlsx(array $headers, array $rows): void
    {
        // ── shared strings ──
        $strings = [];
        $strIndex = [];

        $addStr = function (string $val) use (&$strings, &$strIndex): int {
            if (! isset($strIndex[$val])) {
                $strIndex[$val] = count($strings);
                $strings[] = $val;
            }

            return $strIndex[$val];
        };

        // ── Sheet XML ──
        $sheetXmlRows = '';

        // Header row (row 1)
        $sheetXmlRows .= '<row r="1">';
        foreach ($headers as $ci => $h) {
            $col = $this->xlsxColName($ci);
            $si = $addStr((string) $h);
            $sheetXmlRows .= "<c r=\"{$col}1\" t=\"s\"><v>{$si}</v></c>";
        }
        $sheetXmlRows .= '</row>';

        // Data rows
        foreach ($rows as $ri => $row) {
            $rowNum = $ri + 2;
            $sheetXmlRows .= "<row r=\"{$rowNum}\">";
            foreach ($row as $ci => $val) {
                $col = $this->xlsxColName($ci);
                if (is_int($val) || is_float($val)) {
                    $sheetXmlRows .= "<c r=\"{$col}{$rowNum}\"><v>{$val}</v></c>";
                } else {
                    $si = $addStr((string) ($val ?? ''));
                    $sheetXmlRows .= "<c r=\"{$col}{$rowNum}\" t=\"s\"><v>{$si}</v></c>";
                }
            }
            $sheetXmlRows .= '</row>';
        }

        // ── Build XML files ──
        $sharedStringsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($strings).'" uniqueCount="'.count($strings).'">';
        foreach ($strings as $s) {
            $sharedStringsXml .= '<si><t xml:space="preserve">'.htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></si>';
        }
        $sharedStringsXml .= '</sst>';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetData>'.$sheetXmlRows.'</sheetData>'
            .'</worksheet>';

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Data Penawaran" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            .'</Relationships>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            .'</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        // ── Write XLSX (ZIP) directly to output ──
        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsxexp_');
        $zip = new \ZipArchive;
        $zip->open($tmpFile, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->addFromString('xl/sharedStrings.xml', $sharedStringsXml);
        $zip->close();

        readfile($tmpFile);
        @unlink($tmpFile);
    }

    private function canViewAllPenawaran($user): bool
    {
        return (bool) ($user && ($this->isSuperadmin($user) || $user->hasPermission('view-all-penawaran')));
    }

    private function resolvePenawaranCompanyFilterId(Request $request, bool $canViewAll): ?int
    {
        if (! $canViewAll) {
            return null;
        }

        $companyId = (int) $request->query('company_id', 0);
        if ($companyId <= 0) {
            return null;
        }

        return Company::query()->whereKey($companyId)->exists() ? $companyId : null;
    }

    private function applyPenawaranListAccess($query, $user, bool $canViewAll, ?int $companyId, ?int $companyFilterId): void
    {
        $query->tanpaPermohonanOrangLain($user, $companyId);

        if ($canViewAll) {
            if ($companyFilterId) {
                $query->where('penawaran.company_id', $companyFilterId);
            }

            return;
        }

        $userId = (int) ($user?->id ?? 0);

        $query->where(function ($accessQuery) use ($userId, $companyId) {
            $accessQuery->where('penawaran.id_user', $userId)
                ->orWhere(function ($visibleQuery) use ($userId, $companyId) {
                    $visibleQuery->visibleToCompany($companyId)
                        ->where(function ($nested) use ($userId, $companyId) {
                            // Penawaran yang user ini menjadi approver-nya (di langkah manapun),
                            // walaupun dibuat oleh pengaju lain.
                            $nested->whereHas('approval.steps', function ($stepQuery) use ($userId) {
                                $stepQuery->where('akses_approve->user_id', $userId);
                            });

                            if ($companyId) {
                                $nested->orWhereHas('sharedCompanies', fn ($sharedQuery) => $sharedQuery->where('companies.id', $companyId));
                            }
                        });
                });
        });
    }

    private function applyPenawaranDocNumberOrdering($query, ?int $companyId, ?int $companyFilterId): void
    {
        $this->applyPenawaranCompanyPriority($query, $companyId, $companyFilterId);

        $query
            ->orderByDesc('dn.year')
            ->orderByDesc('dn.month')
            ->orderByDesc('dn.seq')
            ->orderByDesc('penawaran.id');
    }

    private function normalizePenawaranStatus(string $status): string
    {
        return in_array($status, ['all', 'waiting', 'approved', 'rejected', 'goal'], true)
            ? $status
            : 'all';
    }

    private function normalizePenawaranSort(string $sort): string
    {
        return in_array($sort, ['newest', 'oldest', 'title', 'status'], true)
            ? $sort
            : 'newest';
    }

    private function normalizePenawaranPageSize(int $perPage): int
    {
        return in_array($perPage, [15, 30, 50], true) ? $perPage : 15;
    }

    private function applyPenawaranStatusFilter($query, string $status, bool $hasGoalColumn): void
    {
        if ($status === 'goal') {
            if ($hasGoalColumn) {
                $query->where('penawaran.is_goal', true);
            } else {
                $query->whereRaw('1 = 0');
            }

            return;
        }

        $approvalStatus = match ($status) {
            'waiting' => 'menunggu',
            'approved' => 'disetujui',
            'rejected' => 'ditolak',
            default => null,
        };

        if ($approvalStatus) {
            $query->where('list_approval.module', 'penawaran')
                ->where('list_approval.status', $approvalStatus);
        }
    }

    private function applyPenawaranCompanyPriority($query, ?int $companyId, ?int $companyFilterId): void
    {
        if ($companyId && ! $companyFilterId) {
            $query->orderByRaw('CASE WHEN penawaran.company_id = ? THEN 0 ELSE 1 END ASC', [$companyId]);
        }
    }

    private function applyPenawaranListOrdering(
        $query,
        string $sort,
        ?int $companyId,
        ?int $companyFilterId,
        bool $hasGoalColumn
    ): void {
        if ($sort === 'newest') {
            $this->applyPenawaranDocNumberOrdering($query, $companyId, $companyFilterId);

            return;
        }

        $this->applyPenawaranCompanyPriority($query, $companyId, $companyFilterId);

        if ($sort === 'oldest') {
            $query
                ->orderBy('dn.year')
                ->orderBy('dn.month')
                ->orderBy('dn.seq')
                ->orderBy('penawaran.id');

            return;
        }

        if ($sort === 'title') {
            $query->orderBy('penawaran.judul')
                ->orderByDesc('dn.year')
                ->orderByDesc('dn.month')
                ->orderByDesc('dn.seq')
                ->orderByDesc('penawaran.id');

            return;
        }

        $goalClause = $hasGoalColumn ? 'WHEN penawaran.is_goal = 1 THEN 3' : '';
        $query->orderByRaw("CASE
                WHEN list_approval.module = 'penawaran' AND list_approval.status = 'menunggu' THEN 0
                WHEN list_approval.module = 'penawaran' AND list_approval.status = 'disetujui' THEN 1
                WHEN list_approval.module = 'penawaran' AND list_approval.status = 'ditolak' THEN 2
                {$goalClause}
                ELSE 4
            END ASC")
            ->orderByDesc('dn.year')
            ->orderByDesc('dn.month')
            ->orderByDesc('dn.seq')
            ->orderByDesc('penawaran.id');
    }

    /** Convert zero-based column index to Excel column letters (A, B, … Z, AA, AB …) */
    private function xlsxColName(int $index): string
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $name = chr(65 + $mod).$name;
            $index = (int) (($index - $mod) / 26);
        }

        return $name;
    }
}
