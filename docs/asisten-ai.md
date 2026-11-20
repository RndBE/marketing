# Asisten AI (panel chat di CRM)

Tombol **Asisten AI** di pojok kanan bawah setiap halaman membuka panel chat. AI
tidak hanya menjawab: ia membaca data CRM, membuat penawaran, dan membukakan
halaman, semuanya atas nama pengguna yang login.

## Konsep

**Sales menyusun penawaran**

1. Sales menulis kebutuhan, mis. *"2 unit AWLR radar untuk BBWS Serayu Opak, PPN 11%"*.
2. AI mencari penawaran serupa (utamakan yang goal/disetujui), bundle, komponen, dan PIC.
   Tiap langkah tampil di panel ("Mencari bundle price list…").
3. AI menulis draft (tabel item, pajak, total, asumsi) dan kartu **Draft penawaran**.
4. **Buat penawaran** → penawaran dibuat di CRM (nomor dokumen, cover, approval, syarat:
   sama persis dengan form web). Kartu hasil memberi tombol **Buka** dan **PDF**.
   **Revisi** → sales menulis perubahannya, AI menyusun ulang draft.

**Direksi memantau CRM**

Tanya bebas: *"ringkasan bulan ini"*, *"siapa sales dengan nilai tertinggi kuartal ini"*,
*"prospek yang follow-up-nya terlambat"*. AI mengambil angka dari tool, menulis temuan
utama dulu, lalu tabel, dan menunjuk hal yang perlu perhatian.

**Bertindak di web, bukan sekadar tanya jawab**

- Membuat penawaran langsung di CRM (setelah tombol disetujui).
- `buka-halaman`: membukakan halaman CRM di browser ("bukakan penawaran tadi").
  Panel tetap terbuka setelah pindah halaman dan melanjutkan percakapan.
- Tahu halaman yang sedang dibuka (judul + path), jadi *"ringkas penawaran ini"* di
  halaman detail penawaran langsung mengambil penawaran itu.

## Cara kerjanya

```
Panel (Alpine) ──POST /asisten/pesan──▶ simpan pesan
      │
      └─POST /asisten/{id}/langkah (diulang selama status "lanjut")
              │  1. jalankan tool yang diminta model (sebagai user login)
              │  2. satu putaran /chat/completions ke router LLM
              ▼
        App\Services\AsistenAi ──▶ tool MCP yang sama dengan /mcp/penawaran
              │
        App\Services\RouterLlm ──▶ COPILOT_URL (router.be-stesy.cloud, sama dengan go-hidro)
```

LLM-nya lewat router yang sama dengan chatbot go-hidro; `RouterLlm` adalah port dari
`go-hidro-golang/copilot.go`: streaming `/chat/completions` format OpenAI, payload
`max_tokens`+`thinking` untuk DeepSeek atau `max_completion_tokens` untuk yang lain,
payload yang ditolak 400 dibetulkan lalu dikirim ulang, gangguan sesaat dicoba ulang
(maks 3×), `reasoning_content` dikirim balik di putaran tool, putaran tool dibatasi
(putaran terakhir `tool_choice: none`), dan panggilan tool yang bocor sebagai teks DSML dibuang.

Satu request = satu giliran model, jadi tidak ada request yang lama (aman dari batas
waktu hosting). Riwayat disimpan di tabel `asisten_percakapan` dalam format
`/chat/completions` dan dikirim ulang setiap langkah.

**Progres di panel (meniru ChatGoHidro).** `/langkah` dijawab sebagai SSE:
`data: {"tahap": …}` (paham → pilih → data → timbang/mikir → draft/tulis),
`{"alat": id, "status": ok|gagal}` saat tool selesai, `{"html": …}` jawaban yang terus
tumbuh (dirender server tiap ±0,25 dtk), lalu `{"selesai": …}` atau `{"galat": …}` dan
`[DONE]`. Sebelum teks mengalir, panel menampilkan tahap + penghitung detik + daftar
langkah + kiat bergilir; sesudahnya langkah dilipat jadi "N langkah pengambilan data ·
23 dtk". Tombol ■ menghentikan, **Lanjutkan** meneruskan. Tanpa header
`Accept: text/event-stream`, `/langkah` tetap menjawab JSON biasa.

Di server Plesk, pastikan nginx tidak menahan aliran: respons sudah mengirim
`X-Accel-Buffering: no`; kalau teks tetap muncul sekaligus di akhir, matikan buffering/
kompresi untuk path `/asisten` di pengaturan nginx domain.

| Tool | Siapa | Isi |
|---|---|---|
| `cari-penawaran-serupa`, `cari-bundle`, `cari-komponen`, `cari-pic` | izin `create-penawaran` | sama dengan MCP Claude Code |
| `buat-penawaran` | izin `create-penawaran` | **hanya** jalan lewat tombol Buat penawaran |
| `daftar-penawaran` | `view-penawaran` / lihat-semua | daftar + filter; `id` untuk detail lengkap |
| `daftar-prospek` | `view-prospect` | filter status, kata kunci, follow-up terlambat |
| `ringkasan-crm` | admin / `view-all-penawaran` | penawaran per status, goal, per sales, kunjungan, pipeline prospek |
| `buka-halaman` | semua pengguna asisten | membuka halaman CRM di browser |

## Keamanan

- Semua tool berjalan sebagai pengguna login. Tanpa izin lihat-semua, pengguna hanya
  melihat penawaran/prospek miliknya — tidak pernah lebih luas dari web.
- `buat-penawaran` dijaga di server: langkah otomatis tidak pernah menjalankannya,
  dan tombol persetujuan dikunci baris DB sehingga klik ganda tidak membuat dua penawaran.
- Data yang terkirim ke router LLM: pertanyaan, judul + path halaman yang sedang
  dibuka, dan hasil tool (penawaran, harga, prospek). Email/no. HP PIC dan prospek
  tidak ikut dikirim.
- Endpoint dibatasi 60 request/menit per pengguna.

## Pasang (sekali)

Tidak ada paket composer baru.

1. `php artisan migrate --force` — tabel `asisten_percakapan` dan izin `use-asisten-ai`.
2. Isi `.env` server dengan API key router, lalu `php artisan config:cache`:
   ```
   COPILOT_URL=https://router.be-stesy.cloud/v1
   COPILOT_KUNCI=...            # jangan diberi awalan VITE_
   COPILOT_MODEL=CRM-Marketing  # combo khusus CRM di router
   COPILOT_MAKS_TOKEN=8192      # go-hidro 4096; draft penawaran butuh lebih panjang
   COPILOT_REASONING=high       # reasoning_effort saat thinking (model DeepSeek)
   ```
3. `npm ci && npm run build` (ada JS/CSS baru untuk panel).
4. **Kelola Roles** → centang **Pakai Asisten AI** untuk role sales dan direksi.
   Izin ini sengaja tidak diberikan otomatis karena setiap percakapan memakai kuota LLM.
