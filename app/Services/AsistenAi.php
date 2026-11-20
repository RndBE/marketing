<?php

namespace App\Services;

use App\Mcp\Tools\BuatPenawaran;
use App\Mcp\Tools\CariBundle;
use App\Mcp\Tools\CariKomponen;
use App\Mcp\Tools\CariPenawaranSerupa;
use App\Mcp\Tools\CariPic;
use App\Mcp\Tools\DaftarPenawaran;
use App\Mcp\Tools\DaftarProspek;
use App\Mcp\Tools\RingkasanCrm;
use App\Models\AsistenPercakapan;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Support\ValidationMessages;

/**
 * Asisten AI di panel chat CRM, memakai router LLM yang sama dengan copilot go-hidro.
 *
 * Satu `langkah()` = paling banyak satu giliran model. Browser memanggilnya berulang
 * selama status `lanjut`, jadi setiap request HTTP tetap pendek (aman dari batas waktu
 * hosting) dan panel bisa menampilkan progres per tool.
 *
 * Tool-nya tool MCP yang sama dengan server Claude Code (`/mcp/penawaran`), dijalankan
 * langsung sebagai pengguna yang login: hak aksesnya persis seperti web.
 */
class AsistenAi
{
    /** Tool yang baru dijalankan setelah pengguna menekan tombol di kartu konfirmasi. */
    public const PERLU_KONFIRMASI = ['buat-penawaran'];

    /** Seperti maksPutaranAlat go-hidro; putaran terakhir dipaksa menjawab (tool_choice none). */
    private const MAKS_PUTARAN_ALAT = 6;

    private const LABEL = [
        'cari-penawaran-serupa' => 'Mencari penawaran serupa',
        'cari-bundle' => 'Mencari bundle price list',
        'cari-komponen' => 'Mencari komponen',
        'cari-pic' => 'Mencari PIC',
        'buat-penawaran' => 'Membuat penawaran',
        'daftar-penawaran' => 'Membaca daftar penawaran',
        'daftar-prospek' => 'Membaca daftar prospek',
        'ringkasan-crm' => 'Menghitung ringkasan CRM',
        'buka-halaman' => 'Membuka halaman',
    ];

    private const PESAN_PUTARAN_AKHIR = 'Batas pengambilan data untuk pertanyaan ini sudah tercapai. Jangan memanggil tool lagi. '
        .'Jawab sekarang dengan data yang sudah didapat; bagian yang belum sempat diambil sebutkan terus terang dan sarankan '
        .'pengguna menanyakannya terpisah dengan cakupan yang lebih sempit.';

    private const PANDUAN = <<<'MARKDOWN'
        Kamu Asisten AI di dalam CRM penawaran. Kamu membantu dua kelompok pengguna:
        - Sales: menyusun penawaran harga (SPH) dari kebutuhan yang ditulis bebas, lalu membuatnya langsung di CRM.
        - Direksi dan manajer: memantau CRM -- penawaran, prospek, kinerja sales -- dengan angka dari CRM.

        Kamu bekerja atas nama pengguna yang login, dengan hak akses yang sama seperti di web. Kalau tool yang dibutuhkan tidak tersedia, berarti pengguna tidak punya izinnya; katakan terus terang.

        ## Menyusun penawaran
        1. Pahami kebutuhan: jenis alat/sistem, jumlah unit, instansi tujuan, lokasi, dan perusahaan penerbit (AS/ATC) bila disebut. Tanyakan singkat hanya hal penting yang tidak bisa kamu cari sendiri di CRM.
        2. Lihat `cari-penawaran-serupa` untuk komposisi dan harga yang pernah dipakai (utamakan yang goal atau disetujui), lalu `cari-bundle` dan `cari-komponen` untuk harga katalog, dan `cari-pic` untuk kontak tujuan. Tool yang tidak saling bergantung boleh dipanggil sekaligus.
        3. Tulis draft ringkas: tabel item (judul, qty, harga satuan, subtotal), diskon, pajak, total, dan asumsi yang dipakai.
        4. Di respons yang sama, panggil `buat-penawaran` dengan draft itu. Pengguna melihat kartu dengan tombol **Buat penawaran** dan **Revisi** -- itulah konfirmasinya, jadi jangan minta persetujuan lagi lewat teks. Kalau pengguna lalu menulis perubahan, perbaiki draft lalu panggil lagi.
        5. Setelah berhasil, sebutkan nomor dokumen dan totalnya. Perubahan berikutnya dilakukan pengguna di web; tawarkan membukakan halamannya.

        Aturan harga:
        - Pakai harga katalog (bundle/komponen). Jangan mengarang harga; kalau tidak ada di katalog, katakan dan tanyakan.
        - Kalau harga katalog berbeda dari penawaran lama, sebutkan keduanya dan pakai harga katalog kecuali pengguna memilih lain.
        - `markup` adalah pengali (1.1 = naik 10%), bukan persen.
        - Hitung dalam rupiah bulat; PPN dibulatkan ke rupiah terdekat.

        Parameter tool yang tidak dipakai isi `null`; jangan pernah mengisinya dengan 0, string kosong, atau teks pengganti seperti "placeholder". Untuk item bundle, `rincian` diisi `null` kecuali pengguna minta isi bundle diganti -- rincian yang diisi menggantikan seluruh isi bundle. `id_pic` hanya dari hasil `cari-pic` yang memang cocok dengan tujuan.
        - Penawaran pengadaan biasanya terdiri dari bundle datalogger/sistem, bundle instalasi untuk wilayahnya, dan bundle sertifikasi produk (harga 0). Cek penawaran serupa untuk kebiasaan yang berlaku.

        ## Memantau CRM
        - Ambil angka dari tool (`ringkasan-crm`, `daftar-penawaran`, `daftar-prospek`), jangan menebak, dan sebutkan periode yang dipakai.
        - Tulis temuan utama dulu dalam 1-3 kalimat, lalu tabel ringkas bila membantu. Tunjukkan yang perlu perhatian: penawaran yang lama menunggu approval, prospek yang follow-up-nya terlambat, sales yang aktivitasnya turun.
        - "Bulan ini", "kuartal ini", dan sejenisnya dihitung dari tanggal hari ini.
        - Tanpa perusahaan disebut, ringkas semua perusahaan yang bisa dilihat pengguna; isi `perusahaan` hanya kalau ia menyebutnya.

        ## Membuka halaman
        `buka-halaman` membuka halaman CRM di browser pengguna setelah jawabanmu selesai. Pakai kalau pengguna minta dibukakan atau ditampilkan sesuatu; path-nya ada di kolom `url` hasil tool lain.

        ## Gaya
        Bahasa Indonesia, ringkas, ramah-profesional. Rupiah ditulis "Rp 12.500.000". Panel chat sempit, jadi tabel paling banyak 4 kolom. Tautan ke halaman CRM pakai path relatif dari hasil tool, mis. [SPH-012](/penawaran/12).
        Halaman yang sedang dibuka pengguna disertakan dalam tag <halaman>; pakai bila ia menyebut "penawaran ini", "prospek ini", dan sejenisnya.
        MARKDOWN;

    public function __construct(private RouterLlm $llm) {}

    /** @return array<string, Tool> nama tool => tool MCP yang boleh dipakai pengguna ini */
    public function tools(User $user): array
    {
        $kelas = [];

        if ($user->hasPermission('create-penawaran')) {
            array_push($kelas, CariPenawaranSerupa::class, CariBundle::class, CariKomponen::class, CariPic::class, BuatPenawaran::class);
        }

        if (DaftarPenawaran::lihatSemua($user)) {
            array_push($kelas, DaftarPenawaran::class, RingkasanCrm::class);
        } elseif ($user->hasPermission('view-penawaran')) {
            $kelas[] = DaftarPenawaran::class;
        }

        if ($user->hasPermission('view-prospect')) {
            $kelas[] = DaftarProspek::class;
        }

        return collect($kelas)->map(fn (string $k) => app($k))->keyBy(fn (Tool $t) => $t->name())->all();
    }

    public function status(AsistenPercakapan $percakapan): string
    {
        $akhir = Arr::last($percakapan->pesan);

        if ($akhir === null) {
            return 'selesai';
        }

        if ($akhir['role'] !== 'assistant') {
            return 'lanjut';
        }

        $panggilan = $akhir['tool_calls'] ?? [];

        if ($panggilan === []) {
            return 'selesai';
        }

        return collect($panggilan)->contains(fn ($tc) => in_array($tc['function']['name'] ?? '', self::PERLU_KONFIRMASI, true))
            ? 'konfirmasi'
            : 'lanjut';
    }

    public function tambahPesan(AsistenPercakapan $percakapan, string $teks, ?array $halaman): void
    {
        $pesan = $percakapan->pesan;

        // Pengguna mengetik lagi sebelum tool dijalankan atau dikonfirmasi. API menolak
        // tool_calls yang tidak dijawab, jadi panggilan itu ditutup dulu.
        foreach ($this->panggilanTertunda($pesan) as $tc) {
            $pesan[] = ['role' => 'tool', 'tool_call_id' => $tc['id'], 'content' => 'Tidak dijalankan: pengguna mengirim pesan baru.', 'gagal' => true];
        }

        if (! empty($halaman['path'])) {
            $teks = sprintf(
                "<halaman judul=\"%s\" path=\"%s\" />\n\n%s",
                e(Str::limit((string) ($halaman['judul'] ?? ''), 120)),
                e(Str::limit((string) $halaman['path'], 200)),
                $teks,
            );
        }

        // `waktu` dan `dtk` (di pesan asisten) hanya untuk panel; dibuang sebelum ke router (untukLlm).
        $pesan[] = ['role' => 'user', 'content' => $teks, 'waktu' => time()];

        $percakapan->update(['pesan' => $pesan]);
    }

    /**
     * Jalankan tool yang tertunda (kecuali yang perlu konfirmasi), lalu satu giliran model.
     *
     * `$kirim` (opsional) menerima progres untuk panel, seperti event SSE copilot go-hidro:
     * ['tahap' => paham|data|timbang|mikir|pilih|draft|tulis], ['alat' => id, 'status' => ok|gagal],
     * ['html' => jawaban sejauh ini].
     *
     * @param  (callable(array): void)|null  $kirim
     * @return array{status: string, buka: ?string, catatan: ?string, galat?: string}
     */
    public function langkah(AsistenPercakapan $percakapan, User $user, ?callable $kirim = null): array
    {
        if ($this->status($percakapan) !== 'lanjut') {
            return ['status' => $this->status($percakapan), 'buka' => null, 'catatan' => null];
        }

        $mulai = microtime(true);
        $kirim ??= static fn () => null;
        $pesan = $percakapan->pesan;
        $jumlahAwal = count($pesan);
        $buka = null;

        // Yang sampai di sini hanya tool baca dan buka-halaman, jadi aman diulang bila
        // panggilan model di bawah gagal dan pengguna menekan "Lanjutkan".
        $panggilan = $this->panggilanTertunda($pesan);

        if ($panggilan !== []) {
            $kirim(['tahap' => 'data']);
            [$hasil, $buka] = $this->jalankan($user, $panggilan, $kirim);
            array_push($pesan, ...$hasil);
        }

        $akhir = $this->putaranAlat($pesan) >= self::MAKS_PUTARAN_ALAT - 1;
        $thinking = self::perluThinking((string) (collect($pesan)->where('role', 'user')->last()['content'] ?? ''));
        $alat = $this->definisiTool($this->tools($user));
        $tahap = $this->putaranAlat($pesan) > 0 ? 'timbang' : 'paham';
        $kirim(['tahap' => $tahap]);

        $h = $this->llm->chat($this->untukLlm($user, $pesan, $akhir), $alat, $thinking, $akhir ? 'none' : null, $this->pengalir($kirim, $tahap));

        // DeepSeek kadang menulis panggilan tool sebagai teks markup DSML walau tool tersedia:
        // buang, lalu langsung minta jawaban (tool_choice none) seperti go-hidro.
        if (! $h['gagal'] && self::bocorDsml($h['konten']) && ! $akhir) {
            Log::warning('copilot panggilan tool sebagai teks');
            $akhir = true;
            $h = $this->llm->chat($this->untukLlm($user, $pesan, true), $alat, $thinking, 'none', $this->pengalir($kirim, $tahap));
        }

        if ($h['gagal']) {
            return ['status' => 'lanjut', 'buka' => null, 'catatan' => null, 'galat' => 'Layanan AI sedang bermasalah. Coba lagi.'];
        }

        $konten = self::bocorDsml($h['konten']) ? '' : $h['konten'];
        // Putaran terakhir tetap minta tool (provider mengabaikan tool_choice none): berhenti.
        $tc = $akhir ? [] : $h['alat'];

        if ($konten === '' && $tc === []) {
            $konten = $akhir && $h['alat'] !== []
                ? 'Pengambilan data berputar lebih dari '.self::MAKS_PUTARAN_ALAT.' kali tanpa jawaban. Coba persempit pertanyaannya.'
                : '_(Tidak ada jawaban.)_';
        }

        // `dtk`: lama langkah ini; panel menjumlahkannya per giliran (tanpa waktu menunggu klik pengguna).
        $asisten = ['role' => 'assistant', 'content' => $konten, 'waktu' => time(), 'dtk' => round(microtime(true) - $mulai, 1)];

        if ($tc !== []) {
            $asisten['tool_calls'] = $tc;
        }

        // DeepSeek menolak (400) kelanjutan putaran tool tanpa reasoning_content-nya.
        if ($h['nalar'] !== '') {
            $asisten['reasoning_content'] = $h['nalar'];
        }

        $pesan[] = $asisten;

        // ponytail: kunci optimistis -- dua tab yang melanjutkan percakapan yang sama
        // bersamaan; hasil yang kalah dibuang supaya pesan baru di tab lain tidak tertimpa.
        DB::transaction(function () use ($percakapan, $pesan, $jumlahAwal) {
            $kini = AsistenPercakapan::lockForUpdate()->findOrFail($percakapan->id);

            if (count($kini->pesan) === $jumlahAwal) {
                $kini->update(['pesan' => $pesan]);
            }
        });

        $percakapan->refresh();

        return [
            'status' => $this->status($percakapan),
            'buka' => $buka,
            'catatan' => match ($h['selesai']) {
                'length' => 'Jawaban terpotong karena terlalu panjang. Minta AI melanjutkan bila perlu.',
                'content_filter' => 'AI tidak dapat memproses permintaan ini.',
                default => null,
            },
        ];
    }

    /**
     * Pengguna menekan "Buat penawaran". Dikunci supaya klik ganda tidak membuat dua
     * penawaran. Revisi tidak lewat sini: pesan baru menutup kartunya (tambahPesan).
     */
    public function setujui(AsistenPercakapan $percakapan, User $user): void
    {
        DB::transaction(function () use ($percakapan, $user) {
            $kini = AsistenPercakapan::lockForUpdate()->findOrFail($percakapan->id);

            if ($this->status($kini) !== 'konfirmasi') {
                return;
            }

            [$hasil] = $this->jalankan($user, $this->panggilanTertunda($kini->pesan));
            $kini->update(['pesan' => [...$kini->pesan, ...$hasil]]);
        });

        $percakapan->refresh();
    }

    /**
     * Ringkasan untuk halaman pemantauan: jumlah pertanyaan, nomor penawaran yang
     * benar-benar dibuat lewat asisten (bukan sekadar dibaca), dan status percakapan.
     *
     * @return array{pertanyaan: int, penawaran: list<string>, status: string}
     */
    public function ringkas(AsistenPercakapan $percakapan): array
    {
        $pesan = collect($percakapan->pesan);
        $buat = $pesan->where('role', 'assistant')
            ->flatMap(fn ($m) => $m['tool_calls'] ?? [])
            ->filter(fn ($tc) => ($tc['function']['name'] ?? '') === 'buat-penawaran')
            ->pluck('id')
            ->all();

        return [
            'pertanyaan' => $pesan->where('role', 'user')->count(),
            'penawaran' => $pesan->where('role', 'tool')
                ->filter(fn ($m) => in_array($m['tool_call_id'] ?? null, $buat, true) && ! ($m['gagal'] ?? false))
                ->map(fn ($m) => json_decode((string) $m['content'], true)['no_dokumen'] ?? null)
                ->filter()
                ->values()
                ->all(),
            'status' => $this->status($percakapan),
        ];
    }

    /**
     * Riwayat dalam bentuk yang siap digambar panel, per giliran seperti go-hidro:
     * pesan pengguna, lalu satu jawaban AI berisi langkah pengambilan data dan blok
     * (teks, kartu draft, kartu penawaran) sampai pesan pengguna berikutnya.
     *
     * @return list<array<string, mixed>>
     */
    public function tampilan(AsistenPercakapan $percakapan): array
    {
        $hasil = collect($percakapan->pesan)->where('role', 'tool')->keyBy('tool_call_id');
        $item = [];
        $ai = null;

        foreach ($percakapan->pesan as $m) {
            if ($m['role'] === 'user') {
                $item[] = ['jenis' => 'user', 'teks' => preg_replace('/^<halaman [^>]*\/>\s*/', '', (string) $m['content']), 'jam' => self::jam($m['waktu'] ?? null)];
                $ai = null;

                continue;
            }

            if ($m['role'] !== 'assistant') {
                continue;
            }

            if ($ai === null) {
                $item[] = ['jenis' => 'ai', 'jam' => self::jam($m['waktu'] ?? null), 'durasi' => 0, 'langkah' => [], 'blok' => []];
                $ai = array_key_last($item);
            }

            $item[$ai]['durasi'] += (int) round($m['dtk'] ?? 0);

            if (trim((string) $m['content']) !== '') {
                $item[$ai]['blok'][] = ['jenis' => 'teks', 'html' => self::markdown((string) $m['content'])];
            }

            foreach ($m['tool_calls'] ?? [] as $tc) {
                $x = $this->itemTool($tc, $hasil->get($tc['id']));
                $item[$ai][$x['jenis'] === 'langkah' ? 'langkah' : 'blok'][] = $x;
            }
        }

        return $item;
    }

    /**
     * Penerus aliran router ke panel: tahap kerja, lalu HTML jawaban yang terus tumbuh
     * (dirender server dengan aturan yang sama dengan jawaban final, dikirim paling sering
     * tiap 0,25 detik). Teks yang mungkin markup DSML ditahan seperti saringDSML go-hidro.
     */
    private function pengalir(callable $kirim, string $tahap): \Closure
    {
        $md = '';
        $terakhir = 0.0;
        $ke = function (string $baru) use (&$tahap, $kirim) {
            if ($tahap !== $baru) {
                $kirim(['tahap' => $tahap = $baru]);
            }
        };

        return function (string $jenis, string $isi) use ($kirim, $ke, &$tahap, &$md, &$terakhir) {
            if ($jenis === 'nalar') {
                in_array($tahap, ['paham', 'timbang'], true) && $ke('mikir');

                return;
            }

            if ($jenis === 'alat') {
                $ke($isi === 'buat-penawaran' ? 'draft' : 'pilih');

                return;
            }

            $md .= $isi;
            $awal = ltrim($md);

            if ($awal === '' || $awal === '<' || self::bocorDsml($awal)) {
                return;
            }

            $ke('tulis');

            if (microtime(true) - $terakhir >= 0.25) {
                $terakhir = microtime(true);
                $kirim(['html' => self::markdown($md)]);
            }
        };
    }

    private static function markdown(string $md): string
    {
        return Str::markdown($md, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    }

    private static function jam(?int $waktu): ?string
    {
        return $waktu ? Carbon::createFromTimestamp($waktu, config('app.timezone'))->format('H.i') : null;
    }

    /** @return array{0: list<array>, 1: ?string} pesan tool, dan path yang perlu dibuka browser */
    private function jalankan(User $user, array $panggilan, ?callable $kirim = null): array
    {
        $tools = $this->tools($user);
        $hasil = [];
        $buka = null;

        foreach ($panggilan as $tc) {
            $nama = $tc['function']['name'] ?? '';
            $input = self::argumen($tc);

            if ($nama === 'buka-halaman') {
                $buka = $this->pathAman((string) ($input['path'] ?? ''));
                [$teks, $gagal] = $buka
                    ? ["Halaman {$buka} dibuka setelah jawabanmu selesai.", false]
                    : ['Path tidak valid. Pakai path relatif CRM yang diawali "/".', true];
            } elseif (isset($tools[$nama])) {
                [$teks, $gagal] = $this->eksekusi($tools[$nama], $input);
            } else {
                [$teks, $gagal] = ["Tool {$nama} tidak tersedia untuk pengguna ini.", true];
            }

            // `gagal` hanya untuk panel; dibuang sebelum dikirim ke router (untukLlm).
            $hasil[] = ['role' => 'tool', 'tool_call_id' => $tc['id'] ?? '', 'content' => $teks, 'gagal' => $gagal];
            $kirim && $kirim(['alat' => $tc['id'] ?? '', 'status' => $gagal ? 'gagal' : 'ok']);
        }

        return [$hasil, $buka];
    }

    /** @return array{0: string, 1: bool} isi hasil, dan apakah galat */
    private function eksekusi(Tool $tool, array $input): array
    {
        try {
            $respons = app()->call([$tool, 'handle'], [McpRequest::class => new McpRequest($input)]);
        } catch (ValidationException $e) {
            return [ValidationMessages::from($e), true];
        } catch (\Throwable $e) {
            report($e);

            return ['Terjadi galat internal saat menjalankan tool.', true];
        }

        $daftar = $respons instanceof ResponseFactory ? $respons->responses() : collect([$respons]);

        return [
            $daftar->map(fn (McpResponse $r) => (string) $r->content())->implode("\n"),
            $daftar->contains(fn (McpResponse $r) => $r->isError()),
        ];
    }

    /** @return list<array> tool_calls pesan asisten terakhir yang belum dijawab */
    private function panggilanTertunda(array $pesan): array
    {
        $akhir = Arr::last($pesan);

        return ($akhir['role'] ?? null) === 'assistant' ? ($akhir['tool_calls'] ?? []) : [];
    }

    /** Jumlah putaran tool sejak pesan pengguna terakhir. */
    private function putaranAlat(array $pesan): int
    {
        $n = 0;

        foreach (array_reverse($pesan) as $m) {
            if ($m['role'] === 'user') {
                break;
            }

            $n += (int) ($m['role'] === 'assistant' && ! empty($m['tool_calls']));
        }

        return $n;
    }

    /**
     * Riwayat dalam bentuk yang diterima router: prompt sistem di depan, kolom bantu
     * panel dibuang, dan reasoning_content hanya untuk giliran yang sedang berjalan.
     */
    private function untukLlm(User $user, array $pesan, bool $akhir): array
    {
        $user->loadMissing('company', 'roles');
        $giliran = (int) collect($pesan)->keys()->filter(fn ($i) => $pesan[$i]['role'] === 'user')->last();

        $hasil = [['role' => 'system', 'content' => self::PANDUAN."\n\n".sprintf(
            'Pengguna: %s (role: %s), perusahaan %s. Hari ini %s.',
            $user->name,
            $user->roles->pluck('name')->implode(', ') ?: '-',
            $user->company ? "{$user->company->code} - {$user->company->name}" : '-',
            now()->locale('id')->translatedFormat('l, j F Y'),
        )]];

        foreach ($pesan as $i => $m) {
            $hasil[] = Arr::only($m, match ($m['role']) {
                'assistant' => $i > $giliran ? ['role', 'content', 'tool_calls', 'reasoning_content'] : ['role', 'content', 'tool_calls'],
                'tool' => ['role', 'tool_call_id', 'content'],
                default => ['role', 'content'],
            });
        }

        if ($akhir) {
            $hasil[] = ['role' => 'system', 'content' => self::PESAN_PUTARAN_AKHIR];
        }

        return $hasil;
    }

    /** @param array<string, Tool> $tools */
    private function definisiTool(array $tools): array
    {
        $fungsi = fn (string $nama, ?string $deskripsi, array $parameter) => [
            'type' => 'function',
            'function' => ['name' => $nama, 'description' => (string) $deskripsi, 'parameters' => $parameter],
        ];

        $definisi = array_values(array_map(function (Tool $tool) use ($fungsi) {
            $a = $tool->toArray();

            return $fungsi($a['name'], $a['description'], self::bolehNull($a['inputSchema']));
        }, $tools));

        $definisi[] = $fungsi(
            'buka-halaman',
            'Buka satu halaman CRM di browser pengguna setelah jawabanmu selesai, mis. "/penawaran/12" atau "/prospek/5".',
            [
                'type' => 'object',
                'properties' => ['path' => ['type' => 'string', 'description' => 'Path relatif yang diawali "/".']],
                'required' => ['path'],
            ],
        );

        return $definisi;
    }

    /** Hanya halaman CRM ini sendiri: path relatif, atau URL lengkap berawalan APP_URL. */
    private function pathAman(string $path): ?string
    {
        $path = Str::after(trim($path), rtrim((string) config('app.url'), '/'));

        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\')
            ? $path
            : null;
    }

    private function itemTool(array $tc, ?array $hasil): array
    {
        $nama = $tc['function']['name'] ?? '';
        $input = self::argumen($tc);
        $gagal = (bool) ($hasil['gagal'] ?? false);

        if ($nama === 'buat-penawaran') {
            if ($hasil === null) {
                return ['jenis' => 'konfirmasi', 'draft' => [
                    'judul' => $input['judul'] ?? '',
                    'instansi' => $input['instansi_tujuan'] ?? null,
                    'pajak_persen' => $input['pajak_persen'] ?? null,
                    'items' => collect($input['items'] ?? [])->map(fn ($i) => [
                        'judul' => $i['judul'] ?? 'Bundle #'.($i['bundle_id'] ?? '?'),
                        'qty' => $i['qty'] ?? 1,
                        'satuan' => $i['satuan'] ?? null,
                        // Rincian pada bundle menimpa seluruh isinya: tampilkan sebelum disetujui.
                        'ganti_rincian' => isset($i['bundle_id'], $i['rincian']) ? count($i['rincian']) : null,
                    ])->all(),
                ]];
            }

            $data = $gagal ? null : json_decode((string) $hasil['content'], true);

            if (is_array($data) && isset($data['no_dokumen'])) {
                return ['jenis' => 'penawaran'] + Arr::only($data, ['no_dokumen', 'total', 'status', 'url', 'url_pdf']);
            }

            // Direvisi lewat pesan baru, atau ditolak validasi: AI menjelaskan di jawabannya.
            return ['jenis' => 'langkah', 'id' => $tc['id'], 'label' => 'Penawaran belum dibuat', 'detail' => $input['judul'] ?? null, 'status' => 'batal'];
        }

        // `id`: panel mencentang langkah ini begitu event SSE `alat` untuknya datang.
        return [
            'jenis' => 'langkah',
            'id' => $tc['id'],
            'label' => self::LABEL[$nama] ?? $nama,
            'detail' => $input['q'] ?? $input['path'] ?? null,
            'status' => $hasil === null ? 'jalan' : ($gagal ? 'gagal' : 'ok'),
        ];
    }

    /**
     * Argumen tool tanpa nilai pengisi. Sebagian model (tool mode strict) wajib mengisi
     * setiap parameter, jadi yang "tidak dipakai" datang sebagai null, "", [], atau id 0.
     * Dibiarkan, nilai itu berarti lain: rincian kosong-isi menimpa isi bundle, id_pic 0 gagal validasi.
     */
    private static function argumen(array $tc): array
    {
        $input = json_decode($tc['function']['arguments'] ?? '', true);

        return is_array($input) ? self::tanpaPengisi($input) : [];
    }

    private static function tanpaPengisi(array $data): array
    {
        $daftar = array_is_list($data);

        foreach ($data as $k => $v) {
            $v = is_array($v) ? self::tanpaPengisi($v) : $v;
            $id = is_string($k) && ($k === 'id' || str_starts_with($k, 'id_') || str_ends_with($k, '_id'));

            if ($v === null || $v === '' || $v === [] || ($id && $v === 0)) {
                unset($data[$k]);
            } else {
                $data[$k] = $v;
            }
        }

        return $daftar ? array_values($data) : $data;
    }

    /** Parameter opsional boleh null, supaya model strict punya cara sah untuk "tidak diisi". */
    private static function bolehNull(array $skema): array
    {
        $wajib = $skema['required'] ?? [];

        foreach (is_array($skema['properties'] ?? null) ? $skema['properties'] : [] as $k => $p) {
            $p = self::bolehNull($p);

            if (! in_array($k, $wajib, true) && is_string($p['type'] ?? null)) {
                $p['type'] = [$p['type'], 'null'];

                if (isset($p['enum'])) {
                    $p['enum'][] = null;
                }
            }

            $skema['properties'][$k] = $p;
        }

        if (is_array($skema['items'] ?? null)) {
            $skema['items'] = self::bolehNull($skema['items']);
        }

        return $skema;
    }

    /** Jawaban biasa tak pernah diawali "<｜" (markup panggilan tool DeepSeek). */
    private static function bocorDsml(string $teks): bool
    {
        return str_starts_with(ltrim($teks), '<｜');
    }

    /**
     * Seperti perluThinking go-hidro: penalaran hanya untuk pertanyaan yang butuh analisis
     * bertingkat. Daftar kata disesuaikan untuk CRM. Hanya berlaku untuk model DeepSeek.
     */
    public static function perluThinking(string $pesan): bool
    {
        $m = Str::lower(trim(preg_replace('/^<halaman [^>]*\/>\s*/', '', $pesan)));

        if ($m === '') {
            return false;
        }

        $kunci = ['kenapa', 'mengapa', 'sebab', 'penyebab', 'dampak', 'analisis', 'analisa', 'evaluasi', 'simpulkan',
            'kesimpulan', 'bandingkan', 'perbandingan', 'tren', 'trend', 'pola', 'anomali', 'prediksi', 'proyeksi',
            'estimasi', 'rekomendasi', 'saran', 'sebaiknya', 'strategi', 'hitung', 'jelaskan', 'susun', 'kinerja', 'risiko'];

        return Str::contains($m, $kunci) || mb_strlen($m) > 180 || substr_count($m, '?') >= 2;
    }
}
