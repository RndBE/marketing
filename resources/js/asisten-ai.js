// Panel Asisten AI, cara kerjanya mengikuti ChatGoHidro (go-hidro-next):
// - /langkah dibaca sebagai SSE: {tahap} kerja yang sedang berjalan, {alat} tool selesai,
//   {html} jawaban yang terus tumbuh, lalu {selesai} (riwayat terbaru) atau {galat}, dan [DONE].
// - Sebelum jawaban mengalir, gelembung AI menampilkan tahap, penghitung waktu, daftar langkah,
//   kerangka teks, dan kiat bergilir supaya penantian tidak terasa kosong; setelah itu langkah
//   dilipat jadi satu baris "N langkah pengambilan data · 23 dtk".
// Server menjalankan satu giliran model per /langkah; panel memanggilnya berulang selama status
// `lanjut`, jadi tidak ada request yang lama. Percakapan & status buka disimpan di localStorage.

const BATAS_LANGKAH = 25;

const TAHAP = {
    paham: 'Memahami pertanyaan',
    pilih: 'Menentukan data yang dibutuhkan',
    data: 'Mengambil data dari CRM',
    timbang: 'Menimbang hasil',
    mikir: 'Berpikir',
    draft: 'Menyusun draft penawaran',
    tulis: 'Menyusun jawaban',
};

// Bergilir tiap 5 detik setelah 6 detik pertama, seperti KIAT di ChatGoHidro.
const KIAT = [
    'Data diambil langsung dari CRM, bukan dari ingatan AI.',
    'Harga selalu dari katalog price list; penawaran lama dipakai sebagai acuan.',
    'Penawaran baru dibuat setelah Anda menekan tombol Buat penawaran.',
    'Minta “bukakan halamannya” untuk langsung membuka penawaran atau prospek.',
    'Tekan tombol ■ di kolom pesan untuk menghentikan jawaban kapan saja.',
];

const baca = (kunci) => {
    try {
        return localStorage.getItem(kunci);
    } catch {
        return null;
    }
};

const tulis = (kunci, nilai) => {
    try {
        nilai === null ? localStorage.removeItem(kunci) : localStorage.setItem(kunci, nilai);
    } catch {
        // Mode privat / penyimpanan diblokir: panel tetap jalan, hanya tidak diingat.
    }
};

const jamSekarang = () => new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

/** Baca aliran SSE sampai habis (port bacaSse go-hidro-next). @returns true bila [DONE] diterima */
async function bacaSse(res, onEvent) {
    const reader = res.body.getReader();
    const dec = new TextDecoder();
    let buf = '';
    let selesai = false;

    for (;;) {
        const { done, value } = await reader.read();

        if (done) {
            break;
        }

        buf += dec.decode(value, { stream: true });
        const baris = buf.split('\n');
        buf = baris.pop() ?? '';

        for (const b of baris) {
            if (!b.startsWith('data:')) {
                continue;
            }

            const data = b.slice(5).trim();

            if (data === '[DONE]') {
                selesai = true;
                continue;
            }

            try {
                const ev = JSON.parse(data);

                if (ev && typeof ev === 'object') {
                    onEvent(ev);
                }
            } catch {
                // potongan rusak: lewati
            }
        }
    }

    return selesai;
}

export default (config) => ({
    terbuka: false,
    riwayatTerbuka: false,
    daftar: [],
    id: null,
    item: [],
    status: 'selesai',
    sibuk: false,
    galat: null,
    catatan: null,
    dihentikan: false,
    teks: '',
    revisi: false,
    bukaNanti: null,
    // Selama satu langkah berjalan (dari SSE, tidak disimpan).
    tahap: null,
    alirHtml: '',
    alatSelesai: {},
    mulai: 0,
    kini: Date.now(),
    _detak: null,
    _pengendali: null,

    // Per pengguna: satu browser bisa dipakai bergantian beberapa akun.
    kunci(nama) {
        return `asisten.${config.pengguna}.${nama}`;
    },

    init() {
        this.terbuka = baca(this.kunci('terbuka')) === '1';
        const id = Number(baca(this.kunci('id')));

        if (id) {
            this.muat(id);
        }

        this.$watch('terbuka', (buka) => {
            tulis(this.kunci('terbuka'), buka ? '1' : '0');

            if (buka) {
                this.$nextTick(() => {
                    this.gulir(true);
                    this.$refs.input?.focus();
                });
            }
        });

        this.$watch('alirHtml', () => this.gulir());
    },

    // ---- tampilan ----

    /** Riwayat + gelembung AI sementara selama pertanyaan baru belum punya jawaban. */
    get tampil() {
        return this.sibuk && this.item.at(-1)?.jenis === 'user'
            ? [...this.item, { jenis: 'ai', jam: jamSekarang(), durasi: 0, langkah: [], blok: [] }]
            : this.item;
    },

    bekerja(i) {
        return this.sibuk && i === this.tampil.length - 1;
    },

    /** Belum ada teks jawaban sama sekali: tampilkan gelembung "berpikir". */
    menunggu(it, i) {
        return this.bekerja(i) && !this.alirHtml && !it.blok.some((b) => b.jenis === 'teks');
    },

    statusLangkah(l) {
        return this.alatSelesai[l.id] ?? l.status;
    },

    labelTahap() {
        return `${TAHAP[this.tahap] ?? TAHAP.paham}…`;
    },

    detik() {
        return this.mulai ? Math.max(0, Math.floor((this.kini - this.mulai) / 1000)) : 0;
    },

    lama(s) {
        return s < 60 ? `${s} dtk` : `${Math.floor(s / 60)} mnt ${s % 60} dtk`;
    },

    kiat() {
        const d = this.detik();

        return d >= 6 ? KIAT[Math.floor((d - 6) / 5) % KIAT.length] : null;
    },

    ringkasLangkah(it, i) {
        const n = it.langkah.length;

        return `${n} langkah pengambilan data${it.durasi && !this.bekerja(i) ? ` · ${this.lama(it.durasi)}` : ''}`;
    },

    // ---- alur ----

    url(akhiran = '') {
        return `${config.dasar}/${this.id}${akhiran}`;
    },

    terapkan(data) {
        this.id = data.id;
        this.item = data.item;
        this.status = data.status;
        tulis(this.kunci('id'), String(data.id));
        this.$nextTick(() => this.gulir());
    },

    /** Ikuti jawaban ke bawah, kecuali pengguna sedang menggulir ke atas membaca. */
    gulir(paksa = false) {
        const isi = this.$refs.isi;

        if (isi && (paksa || isi.scrollHeight - isi.scrollTop - isi.clientHeight < 160)) {
            this.$nextTick(() => (isi.scrollTop = isi.scrollHeight));
        }
    },

    mulaiDetak() {
        this.kini = Date.now();
        clearInterval(this._detak);
        this._detak = setInterval(() => (this.kini = Date.now()), 1000);
    },

    /** @returns {Promise<boolean>} berhasil atau tidak; galatnya ditampilkan panel */
    async kerjakan(fn) {
        this.galat = null;

        try {
            await fn();
            return true;
        } catch (e) {
            this.galat = e.response?.data?.pesan ?? e.response?.data?.message ?? 'Tidak dapat terhubung ke server.';
            return false;
        } finally {
            this.gulir();
        }
    },

    async muat(id) {
        this.id = id;
        this.riwayatTerbuka = false;

        try {
            this.terapkan((await axios.get(this.url())).data);
            this.gulir(true);
        } catch {
            // Percakapan sudah tidak ada atau tidak terbaca: mulai baru tanpa pesan galat.
            this.baru();
        }
    },

    async kirim(teksSaran = null) {
        const pesan = (teksSaran ?? this.teks).trim();

        if (!pesan || this.sibuk) {
            return;
        }

        Object.assign(this, { teks: '', revisi: false, catatan: null, dihentikan: false, sibuk: true, tahap: 'paham', mulai: Date.now() });
        this.$nextTick(() => this.ukurInput());
        this.mulaiDetak();
        // Tampil langsung, tanpa menunggu server.
        this.item.push({ jenis: 'user', teks: pesan, jam: jamSekarang() });
        this.gulir(true);

        const ok = await this.kerjakan(async () => {
            const { data } = await axios.post(config.pesan, {
                percakapan_id: this.id,
                pesan,
                halaman: { judul: document.title, path: location.pathname + location.search },
            });
            this.terapkan(data);
        });

        if (!ok) {
            this.item.pop();
            Object.assign(this, { teks: pesan, sibuk: false, mulai: 0 });
            clearInterval(this._detak);
            return;
        }

        await this.jalan();
    },

    async jalan() {
        this.sibuk = true;
        this.mulai ||= Date.now();
        this.mulaiDetak();

        for (let i = 0; i < BATAS_LANGKAH && this.status === 'lanjut'; i++) {
            if (!(await this.langkah())) {
                break;
            }
        }

        Object.assign(this, { sibuk: false, tahap: null, alirHtml: '', alatSelesai: {}, mulai: 0 });
        clearInterval(this._detak);

        if (this.bukaNanti && this.status === 'selesai') {
            const tujuan = new URL(this.bukaNanti, location.origin);
            this.bukaNanti = null;

            if (tujuan.origin === location.origin) {
                location.assign(tujuan.href);
            }
        }
    },

    /** Satu langkah lewat SSE. @returns {Promise<boolean>} */
    async langkah() {
        const pengendali = (this._pengendali = new AbortController());
        Object.assign(this, { galat: null, alirHtml: '', alatSelesai: {} });

        try {
            const res = await fetch(this.url('/langkah'), {
                method: 'POST',
                credentials: 'same-origin',
                signal: pengendali.signal,
                headers: {
                    Accept: 'text/event-stream',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
            });

            // Galat sebelum aliran dimulai (kunci kosong, sesi habis, batas permintaan) datang sebagai JSON.
            if (!res.ok || !res.headers.get('content-type')?.includes('text/event-stream')) {
                const data = await res.json().catch(() => ({}));
                this.galat = data.pesan ?? data.message ?? `Permintaan gagal (kode ${res.status}). Coba lagi.`;
                return false;
            }

            let hasil = null;
            await bacaSse(res, (ev) => {
                if (ev.tahap) {
                    this.tahap = ev.tahap;
                } else if (ev.alat) {
                    this.alatSelesai = { ...this.alatSelesai, [ev.alat]: ev.status };
                } else if (typeof ev.html === 'string') {
                    this.alirHtml = ev.html;
                } else if (ev.galat) {
                    this.galat = ev.galat;
                } else if (ev.selesai) {
                    hasil = ev.selesai;
                }
            });

            if (!hasil) {
                this.galat ??= 'Koneksi terputus sebelum jawaban selesai.';
                return false;
            }

            this.terapkan(hasil);
            Object.assign(this, { alirHtml: '', alatSelesai: {}, catatan: hasil.catatan ?? null });
            this.bukaNanti = hasil.buka ?? this.bukaNanti;
            return true;
        } catch {
            if (pengendali.signal.aborted) {
                this.dihentikan = true;
            } else {
                this.galat = 'Tidak dapat menjangkau server. Periksa koneksi lalu coba lagi.';
            }

            return false;
        }
    },

    /** Hentikan langkah yang sedang mengalir; riwayat tetap, bisa dilanjutkan. */
    hentikan() {
        this._pengendali?.abort();
    },

    lanjutkan() {
        Object.assign(this, { galat: null, dihentikan: false, mulai: 0 });
        this.jalan();
    },

    async setujui() {
        if (this.sibuk) {
            return;
        }

        Object.assign(this, { sibuk: true, tahap: 'data', mulai: Date.now() });
        this.mulaiDetak();
        const ok = await this.kerjakan(async () => this.terapkan((await axios.post(this.url('/setujui'))).data));

        if (ok) {
            await this.jalan();
        } else {
            this.sibuk = false;
            clearInterval(this._detak);
        }
    },

    // Revisi = pesan biasa; server menutup kartu draft sebelum pesan itu.
    mulaiRevisi() {
        this.revisi = true;
        this.$nextTick(() => this.$refs.input?.focus());
    },

    baru() {
        if (this.sibuk) {
            return;
        }

        Object.assign(this, { id: null, item: [], status: 'selesai', galat: null, catatan: null, dihentikan: false, revisi: false, riwayatTerbuka: false });
        tulis(this.kunci('id'), null);
        this.$nextTick(() => this.$refs.input?.focus());
    },

    async bukaRiwayat() {
        this.riwayatTerbuka = !this.riwayatTerbuka;

        if (this.riwayatTerbuka) {
            this.daftar = (await axios.get(config.daftar)).data;
        }
    },

    // Tautan sumber luar dibuka di tab baru; tautan CRM tetap di tab ini.
    tautan(event) {
        const a = event.target.closest('a');

        if (a && a.origin !== location.origin) {
            event.preventDefault();
            window.open(a.href, '_blank', 'noopener');
        }
    },

    ukurInput() {
        const el = this.$refs.input;

        if (el) {
            el.style.height = 'auto';
            el.style.height = `${Math.min(el.scrollHeight, 160)}px`;
        }
    },

    rupiah(n) {
        return `Rp ${new Intl.NumberFormat('id-ID').format(n ?? 0)}`;
    },
});
