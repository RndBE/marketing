@php
    $pengguna = auth()->user();
    $bisaSusun = $pengguna->hasPermission('create-penawaran');
    $bisaPantau = \App\Mcp\Tools\DaftarPenawaran::lihatSemua($pengguna);

    $saran = array_values(array_filter([
        $bisaSusun ? 'Susunkan penawaran 2 unit AWLR radar untuk BBWS Serayu Opak, pakai PPN 11%' : null,
        $bisaSusun ? 'Cari penawaran AWLR yang pernah goal sebagai acuan harga' : null,
        $bisaPantau ? 'Ringkasan CRM bulan ini' : null,
        $bisaPantau ? 'Siapa sales dengan nilai penawaran tertinggi kuartal ini?' : null,
        $pengguna->hasPermission('view-prospect') ? 'Prospek mana yang follow-up-nya terlambat?' : null,
        $bisaPantau ? null : 'Penawaran saya yang masih menunggu approval',
    ]));

    $subjudul = match (true) {
        $bisaSusun && $bisaPantau => 'Susun penawaran · pantau CRM',
        $bisaPantau => 'Pantau penawaran, prospek & sales',
        default => 'Susun penawaran dari kebutuhan Anda',
    };
@endphp

<div x-data="asistenAi(@js(['pengguna' => $pengguna->id, 'dasar' => url('/asisten'), 'pesan' => route('asisten.pesan'), 'daftar' => route('asisten.index')]))"
    @keydown.escape.window="terbuka = false">

    {{-- Peluncur --}}
    <button type="button" x-show="!terbuka" x-cloak @click="terbuka = true"
        x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-2"
        x-transition:enter-end="opacity-100 translate-y-0"
        class="fixed bottom-5 right-5 z-40 inline-flex items-center gap-2 rounded-full bg-slate-900 py-3 pl-3.5 pr-4 text-sm font-semibold text-white shadow-lg shadow-slate-900/25 ring-1 ring-white/10 transition hover:-translate-y-0.5 hover:bg-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-400">
        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-gradient-to-br from-indigo-400 to-sky-400">
            <i class="ri-sparkling-2-fill text-[13px] leading-none"></i>
        </span>
        Asisten AI
    </button>

    {{-- Panel --}}
    <aside x-show="terbuka" x-cloak role="dialog" aria-label="Asisten AI"
        x-transition:enter="transition ease-[cubic-bezier(0.22,1,0.36,1)] duration-300 motion-reduce:transition-none"
        x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-200 motion-reduce:transition-none"
        x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
        class="fixed inset-y-0 right-0 z-50 flex w-full flex-col border-l border-slate-200 bg-white shadow-2xl sm:w-[440px]">

        {{-- Kepala --}}
        <header class="relative flex items-center gap-3 border-b border-slate-200 px-4 py-3">
            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-indigo-500 to-sky-500 text-white shadow-sm">
                <i class="ri-sparkling-2-fill text-lg leading-none"></i>
            </div>
            <div class="min-w-0 flex-1">
                <div class="text-sm font-semibold text-slate-900">Asisten AI</div>
                <div class="truncate text-xs text-slate-500">{{ $subjudul }}</div>
            </div>
            <button type="button" @click="bukaRiwayat()" title="Riwayat percakapan" aria-label="Riwayat percakapan"
                class="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900">
                <i class="ri-history-line text-lg leading-none"></i>
            </button>
            <button type="button" @click="baru()" title="Percakapan baru" aria-label="Percakapan baru"
                class="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900">
                <i class="ri-chat-new-line text-lg leading-none"></i>
            </button>
            <button type="button" @click="terbuka = false" title="Tutup (Esc)" aria-label="Tutup panel"
                class="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900">
                <i class="ri-close-line text-lg leading-none"></i>
            </button>

            {{-- Riwayat --}}
            <div x-show="riwayatTerbuka" x-cloak @click.outside="riwayatTerbuka = false" x-transition.origin.top.right
                class="absolute right-3 top-full z-10 mt-1 max-h-80 w-72 overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-lg">
                <template x-for="p in daftar" :key="p.id">
                    <button type="button" @click="muat(p.id)"
                        class="block w-full px-3 py-2 text-left hover:bg-slate-50" :class="p.id === id && 'bg-indigo-50/60'">
                        <div class="truncate text-sm text-slate-800" x-text="p.judul"></div>
                        <div class="text-[11px] text-slate-400" x-text="p.waktu"></div>
                    </button>
                </template>
                <div x-show="!daftar.length" class="px-3 py-4 text-center text-xs text-slate-400">Belum ada percakapan.</div>
            </div>
        </header>

        {{-- Isi --}}
        <div x-ref="isi" @click="tautan($event)" class="flex-1 space-y-3 overflow-y-auto bg-slate-50 px-4 py-4">

            {{-- Sapaan --}}
            <div x-show="!item.length && !sibuk" class="flex min-h-full flex-col justify-center py-6">
                <div class="mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-gradient-to-br from-indigo-500 to-sky-500 text-white shadow-md shadow-indigo-500/20">
                    <i class="ri-sparkling-2-fill text-2xl leading-none"></i>
                </div>
                <h3 class="text-lg font-semibold text-slate-900">Halo, {{ \Illuminate\Support\Str::of($pengguna->name)->explode(' ')->first() }}</h3>
                <p class="mt-1 text-sm leading-relaxed text-slate-500">
                    @if ($bisaSusun)
                        Tulis kebutuhan pelanggan, saya susunkan penawarannya dari katalog dan penawaran lama, lalu buatkan di CRM setelah Anda setujui.
                    @else
                        Tanyakan kondisi penawaran, prospek, atau kinerja sales; saya jawab dengan angka dari CRM.
                    @endif
                </p>
                <div class="mt-5 space-y-2">
                    @foreach ($saran as $s)
                        <button type="button" @click="kirim(@js($s))"
                            class="group flex w-full items-start gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm text-slate-700 transition hover:border-indigo-300 hover:bg-indigo-50/40">
                            <i class="ri-arrow-right-up-line mt-0.5 text-slate-400 transition group-hover:text-indigo-500"></i>
                            <span>{{ $s }}</span>
                        </button>
                    @endforeach
                </div>
            </div>

            <template x-for="(it, i) in tampil" :key="i">
                <div>
                    {{-- Pesan pengguna --}}
                    <template x-if="it.jenis === 'user'">
                        <div class="flex flex-col items-end gap-1">
                            <div class="w-fit max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-slate-900 px-3.5 py-2.5 text-sm text-white"
                                x-text="it.teks"></div>
                            <div class="px-1 text-[11px] text-slate-400" x-text="'Anda' + (it.jam ? ' · ' + it.jam : '')"></div>
                        </div>
                    </template>

                    {{-- Satu jawaban AI per pertanyaan: langkah pengambilan data, lalu teks dan kartu --}}
                    <template x-if="it.jenis === 'ai'">
                        <div class="space-y-2.5">
                            <div class="flex items-center gap-1.5 px-1">
                                <i class="ri-sparkling-2-fill text-indigo-600" :class="bekerja(i) && 'animate-pulse'"></i>
                                <span class="text-sm font-semibold text-indigo-700">Asisten AI</span>
                                <span class="text-[11px] text-slate-400" x-text="it.jam ?? ''"></span>
                            </div>

                            <div x-data="{ buka: false }" x-show="menunggu(it, i) || it.langkah.length"
                                :class="menunggu(it, i) && 'space-y-3 rounded-2xl bg-white px-3.5 py-3 shadow-sm ring-1 ring-slate-200'"
                                :role="menunggu(it, i) ? 'status' : null" aria-live="polite">

                                {{-- Sebelum jawaban mengalir: tahap kerja dan penghitung waktu --}}
                                <div x-show="menunggu(it, i)" class="flex items-center gap-2">
                                    <span class="animate-pulse bg-gradient-to-r from-indigo-600 via-sky-500 to-violet-600 bg-clip-text text-sm font-semibold text-transparent"
                                        x-text="labelTahap()"></span>
                                    <span class="ml-auto font-mono text-[11px] tabular-nums text-slate-400" x-text="lama(detik())"></span>
                                </div>

                                {{-- Sesudahnya: langkah dilipat jadi satu baris --}}
                                <button type="button" x-show="!menunggu(it, i)" @click="buka = !buka"
                                    class="flex items-center gap-1.5 px-1 text-xs font-semibold text-slate-500 transition hover:text-slate-800">
                                    <i class="ri-checkbox-circle-fill text-emerald-600"></i>
                                    <span x-text="ringkasLangkah(it, i)"></span>
                                    <i class="ri-arrow-down-s-line transition" :class="(buka || bekerja(i)) && 'rotate-180'"></i>
                                </button>

                                <ol x-show="it.langkah.length && (menunggu(it, i) || buka || bekerja(i))" x-transition.opacity
                                    class="space-y-1.5" :class="!menunggu(it, i) && 'mt-2 border-l-2 border-slate-200 pl-3'">
                                    <template x-for="l in it.langkah" :key="l.id">
                                        <li class="flex items-start gap-2 text-[13px] leading-5">
                                            <span class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center text-[15px] leading-none">
                                                <i x-show="statusLangkah(l) === 'jalan' && bekerja(i)" class="ri-loader-4-line animate-spin text-indigo-600"></i>
                                                <i x-show="statusLangkah(l) === 'jalan' && !bekerja(i)" class="ri-time-line text-slate-400"></i>
                                                <i x-show="statusLangkah(l) === 'ok'" class="ri-checkbox-circle-fill text-emerald-600"></i>
                                                <i x-show="statusLangkah(l) === 'gagal'" class="ri-close-circle-fill text-rose-500"></i>
                                                <i x-show="statusLangkah(l) === 'batal'" class="ri-indeterminate-circle-line text-slate-400"></i>
                                            </span>
                                            <span class="min-w-0" :class="statusLangkah(l) === 'jalan' && bekerja(i) ? 'text-slate-900' : 'text-slate-500'">
                                                <span x-text="l.label"></span><span x-show="l.detail" class="text-slate-400" x-text="' “' + l.detail + '”'"></span>
                                            </span>
                                        </li>
                                    </template>
                                </ol>

                                {{-- Kerangka jawaban dan kiat bergilir --}}
                                <div x-show="menunggu(it, i)" aria-hidden="true" class="space-y-2 animate-pulse">
                                    <span class="block h-2.5 w-full rounded-full bg-slate-100"></span>
                                    <span class="block h-2.5 w-[78%] rounded-full bg-slate-100"></span>
                                    <span class="block h-2.5 w-[52%] rounded-full bg-slate-100"></span>
                                </div>
                                <p x-show="menunggu(it, i) && kiat()" x-transition.opacity.duration.500ms class="flex items-start gap-1.5 text-xs leading-5 text-slate-500">
                                    <i class="ri-sparkling-line mt-0.5 text-violet-500"></i>
                                    <span x-text="kiat()"></span>
                                </p>
                            </div>

                            <template x-for="(b, j) in it.blok" :key="j">
                                <div>
                                    {{-- Teks jawaban (HTML dari markdown, sudah di-escape server) --}}
                                    <template x-if="b.jenis === 'teks'">
                                        <div class="asisten-md rounded-2xl rounded-tl-md bg-white px-3.5 py-2.5 text-sm leading-relaxed text-slate-700 shadow-sm ring-1 ring-slate-200"
                                            x-html="b.html"></div>
                                    </template>

                                    {{-- Draft menunggu persetujuan --}}
                                    <template x-if="b.jenis === 'konfirmasi'">
                                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-3.5">
                                            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-amber-700">
                                                <i class="ri-file-list-3-line text-sm"></i> Draft penawaran
                                            </div>
                                            <div class="mt-1.5 text-sm font-semibold text-slate-900" x-text="b.draft.judul"></div>
                                            <div x-show="b.draft.instansi" class="text-xs text-slate-600" x-text="b.draft.instansi"></div>
                                            <ul class="mt-2 space-y-1 border-t border-amber-200/70 pt-2 text-xs text-slate-700">
                                                <template x-for="(baris, k) in b.draft.items" :key="k">
                                                    <li>
                                                        <div class="flex justify-between gap-3">
                                                            <span class="min-w-0 truncate" x-text="baris.judul"></span>
                                                            <span class="shrink-0 tabular-nums text-slate-500" x-text="baris.qty + ' ' + (baris.satuan ?? '')"></span>
                                                        </div>
                                                        <div x-show="baris.ganti_rincian" class="mt-0.5 text-[11px] font-medium text-rose-700"
                                                            x-text="'⚠ Isi bundle diganti dengan ' + baris.ganti_rincian + ' rincian dari AI'"></div>
                                                    </li>
                                                </template>
                                            </ul>
                                            <div x-show="b.draft.pajak_persen" class="mt-1 text-xs text-slate-500" x-text="'PPN ' + b.draft.pajak_persen + '%'"></div>
                                            <p class="mt-2 text-[11px] text-amber-800/80">Setelah dibuat, penawaran langsung masuk alur approval.</p>
                                            <div class="mt-3 flex gap-2" x-show="status === 'konfirmasi' && !sibuk">
                                                <button type="button" @click="setujui()"
                                                    class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-emerald-600 px-3 py-2 text-sm font-semibold text-white transition hover:bg-emerald-700">
                                                    <i class="ri-check-line"></i> Buat penawaran
                                                </button>
                                                <button type="button" @click="mulaiRevisi()"
                                                    class="inline-flex items-center justify-center gap-1.5 rounded-xl bg-white px-3 py-2 text-sm font-semibold text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50">
                                                    <i class="ri-edit-line"></i> Revisi
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    {{-- Penawaran yang sudah dibuat --}}
                                    <template x-if="b.jenis === 'penawaran'">
                                        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-3.5">
                                            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-emerald-700">
                                                <i class="ri-checkbox-circle-fill text-sm"></i> Penawaran dibuat
                                            </div>
                                            <div class="mt-1.5 font-mono text-sm font-semibold text-slate-900" x-text="b.no_dokumen"></div>
                                            <div class="mt-0.5 flex items-baseline justify-between gap-3 text-xs text-slate-600">
                                                <span x-text="b.status"></span>
                                                <span class="text-sm font-semibold tabular-nums text-slate-900" x-text="rupiah(b.total)"></span>
                                            </div>
                                            <div class="mt-3 flex gap-2">
                                                <a :href="b.url"
                                                    class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-slate-900 px-3 py-2 text-sm font-semibold text-white transition hover:bg-slate-800">
                                                    <i class="ri-external-link-line"></i> Buka
                                                </a>
                                                <a :href="b.url_pdf" target="_blank" rel="noopener"
                                                    class="inline-flex items-center justify-center gap-1.5 rounded-xl bg-white px-3 py-2 text-sm font-semibold text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50">
                                                    <i class="ri-file-pdf-2-line"></i> PDF
                                                </a>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            {{-- Jawaban yang sedang mengalir --}}
                            <div x-show="bekerja(i) && alirHtml"
                                class="asisten-md rounded-2xl rounded-tl-md bg-white px-3.5 py-2.5 text-sm leading-relaxed text-slate-700 shadow-sm ring-1 ring-slate-200"
                                x-html="alirHtml"></div>

                            {{-- Masih bekerja setelah ada teks: baris status ringkas --}}
                            <div x-show="bekerja(i) && !menunggu(it, i)" class="flex items-center gap-2 px-1 text-xs">
                                <span class="flex gap-1">
                                    <span class="h-1.5 w-1.5 animate-bounce rounded-full bg-indigo-400 [animation-delay:-0.3s]"></span>
                                    <span class="h-1.5 w-1.5 animate-bounce rounded-full bg-indigo-400 [animation-delay:-0.15s]"></span>
                                    <span class="h-1.5 w-1.5 animate-bounce rounded-full bg-indigo-400"></span>
                                </span>
                                <span class="font-medium text-slate-600" x-text="labelTahap()"></span>
                                <span class="ml-auto font-mono tabular-nums text-slate-400" x-text="lama(detik())"></span>
                            </div>
                        </div>
                    </template>
                </div>
            </template>

            <div x-show="catatan" x-cloak class="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-amber-200" x-text="catatan"></div>

            {{-- Jawaban terhenti: galat, dihentikan pengguna, atau ditinggal pindah halaman --}}
            <div x-show="!sibuk && (galat || (status === 'lanjut' && item.length))" x-cloak
                class="flex items-start gap-2 rounded-xl px-3 py-2.5 text-sm ring-1"
                :class="galat ? 'bg-rose-50 text-rose-700 ring-rose-200' : 'bg-slate-100 text-slate-600 ring-slate-200'">
                <i class="mt-0.5" :class="galat ? 'ri-error-warning-line' : 'ri-pause-circle-line'"></i>
                <div class="min-w-0 flex-1" x-text="galat ?? (dihentikan ? 'Jawaban dihentikan.' : 'Jawaban belum selesai.')"></div>
                <button type="button" x-show="status === 'lanjut'" @click="lanjutkan()" class="shrink-0 font-semibold underline underline-offset-2">Lanjutkan</button>
            </div>
        </div>

        {{-- Masukan --}}
        <form @submit.prevent="kirim()" class="border-t border-slate-200 bg-white p-3">
            <div x-show="revisi" x-cloak class="mb-2 flex items-center justify-between rounded-lg bg-amber-50 px-3 py-1.5 text-xs text-amber-800">
                <span><i class="ri-edit-line"></i> Tulis apa yang perlu diubah dari draft</span>
                <button type="button" @click="revisi = false" aria-label="Batal revisi"><i class="ri-close-line"></i></button>
            </div>
            <div class="flex items-end gap-2 rounded-2xl border border-slate-200 bg-slate-50 p-1.5 transition focus-within:border-indigo-300 focus-within:bg-white focus-within:ring-4 focus-within:ring-indigo-100">
                <textarea x-ref="input" x-model="teks" rows="1" @input="ukurInput()"
                    @keydown.enter="if (!$event.shiftKey && !$event.isComposing) { $event.preventDefault(); kirim(); }"
                    :placeholder="revisi ? 'Mis. ganti jadi 5 unit, tanpa instalasi…' : 'Tulis kebutuhan atau pertanyaan…'"
                    class="max-h-40 min-h-[2.25rem] flex-1 resize-none border-0 bg-transparent px-2 py-1.5 text-sm text-slate-800 placeholder:text-slate-400 focus:ring-0"></textarea>
                <button type="button" x-show="sibuk" x-cloak @click="hentikan()" aria-label="Hentikan" title="Hentikan jawaban"
                    class="flex h-9 w-9 shrink-0 animate-pulse items-center justify-center rounded-xl bg-rose-100 text-rose-600 transition hover:bg-rose-200">
                    <i class="ri-stop-fill leading-none"></i>
                </button>
                <button type="submit" x-show="!sibuk" :disabled="!teks.trim()" aria-label="Kirim"
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-slate-900 text-white transition hover:bg-slate-800 disabled:bg-slate-300">
                    <i class="ri-send-plane-2-fill leading-none"></i>
                </button>
            </div>
            <p class="mt-1.5 text-center text-[11px] text-slate-400">AI bisa keliru. Periksa angka sebelum dikirim ke pelanggan.</p>
        </form>
    </aside>
</div>
