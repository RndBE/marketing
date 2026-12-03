@extends('layouts.app', ['title' => 'Edit Bundle'])

{{--
    Satu halaman untuk dua harga. $mode 'origin' mengubah harga origin rincian,
    'sekarang' mengubah harga Sekarang (rute *_sekarang). Data bundle dan
    rincian selain harga milik bersama.
--}}
@php
    $sekarang = ($mode ?? 'origin') === 'sekarang';
    $halamanDetail = route($sekarang ? 'price_list.show_sekarang' : 'price_list.show', $product->id);
@endphp

@section('content')
    <div class="w-full">
        <div class="mb-5">
            <h1 class="text-xl font-semibold">{{ $sekarang ? 'Edit Bundle Sekarang' : 'Edit Bundle' }}</h1>
            <div class="text-sm text-slate-500">{{ $product->nama }}</div>
        </div>

        @if (auth()->user()?->hasPermission('view-harga-sekarang'))
            <div class="mb-4 inline-flex rounded-xl border border-slate-200 bg-white p-1 text-sm">
                <a href="{{ route('price_list.edit', $product->id) }}"
                    class="rounded-lg px-4 py-1.5 font-semibold {{ $sekarang ? 'text-slate-600 hover:bg-slate-100' : 'bg-slate-900 text-white' }}">Harga Origin</a>
                <a href="{{ route('price_list.edit_sekarang', $product->id) }}"
                    class="rounded-lg px-4 py-1.5 font-semibold {{ $sekarang ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">Harga Sekarang</a>
            </div>
        @endif

        @if ($errors->any())
            <div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
                <div class="font-semibold mb-1">Periksa input berikut:</div>
                <ul class="list-disc pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('price_list.update', $product->id) }}" class="space-y-3"
            enctype="multipart/form-data">
            @csrf
            @method('PUT')
            @if ($sekarang)
                <input type="hidden" name="kembali" value="sekarang">
            @endif

            <div>
                <label class="block text-xs font-semibold mb-1">Kode (opsional)</label>
                <input name="kode" value="{{ old('kode', $product->kode) }}"
                    class="w-full rounded-xl border {{ $errors->has('kode') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm">
                @error('kode')
                    <div class="mt-1 text-xs text-rose-600">{{ $message }}</div>
                @enderror
            </div>

            <div>
                <label class="block text-xs font-semibold mb-1">Nama</label>
                <input name="nama" value="{{ old('nama', $product->nama) }}"
                    class="w-full rounded-xl border {{ $errors->has('nama') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm"
                    required>
                @error('nama')
                    <div class="mt-1 text-xs text-rose-600">{{ $message }}</div>
                @enderror
            </div>
            <div>
                <label class="block text-xs font-semibold mb-1">Satuan</label>
                <input name="satuan" value="{{ old('satuan', $product->satuan ?? '') }}"
                    class="w-full rounded-xl border {{ $errors->has('satuan') ? 'border-rose-400' : 'border-slate-200' }} px-3 py-2 text-sm bg-white"
                    required>
                @error('satuan')
                    <div class="mt-1 text-xs text-rose-600">{{ $message }}</div>
                @enderror
            </div>

            <div>
                <label class="block text-xs font-semibold mb-1">Deskripsi</label>
                <textarea name="deskripsi" rows="4"
                    class="w-full rounded-xl border {{ $errors->has('deskripsi') ? 'border-rose-400' : 'border-slate-200' }} bg-white px-3 py-2 text-sm">{{ old('deskripsi', $product->deskripsi) }}</textarea>
                @error('deskripsi')
                    <div class="mt-1 text-xs text-rose-600">{{ $message }}</div>
                @enderror
            </div>

            <div>
                <label class="block text-xs font-semibold mb-1">Foto</label>
                @if ($product->foto)
                    <div class="mb-2 flex items-start gap-3">
                        <img src="{{ Storage::url($product->foto) }}" class="w-20 h-20 object-cover rounded-lg">
                        <label class="inline-flex items-center gap-1 cursor-pointer">
                            <input type="checkbox" name="hapus_foto" value="1" class="rounded border-slate-300">
                            <span class="text-xs text-red-600">Hapus foto</span>
                        </label>
                    </div>
                @endif
                <input type="file" name="foto" accept="image/*"
                    class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm file:mr-4 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-slate-50 file:text-slate-700 hover:file:bg-slate-100">
            </div>

            <div class="flex items-center gap-2">
                <input id="is_active" type="checkbox" name="is_active" value="1" {{ old('is_active', $product->is_active ? '1' : '') ? 'checked' : '' }} class="rounded border-slate-300">
                <label for="is_active" class="text-sm">Aktif</label>
            </div>

            <div class="flex justify-end gap-2">
                <a href="{{ $halamanDetail }}"
                    class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold hover:bg-slate-50">Kembali</a>
                <button
                    class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Simpan</button>
            </div>
        </form>
        <hr class="my-8 border-slate-200">

        <div class="rounded-2xl border border-slate-200 bg-white p-5">
            <div class="flex items-center justify-between mb-3">
                <div>
                    <div class="text-sm font-semibold">Item dalam Bundle</div>
                    <div class="text-xs text-slate-500">
                        Tambah / edit / hapus tanpa reload.
                        @if ($sekarang)
                            Harga yang diisi di sini adalah Harga Sekarang; Harga Origin tidak berubah.
                        @elseif (auth()->user()?->hasPermission('view-harga-sekarang'))
                            Harga yang diisi di sini adalah Harga Origin; Harga Sekarang diubah di tab Harga Sekarang.
                        @endif
                    </div>
                </div>
                <a href="{{ $halamanDetail }}"
                    class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold hover:bg-slate-50">Preview</a>
            </div>

            <form id="add-detail-form" method="POST"
                action="{{ route($sekarang ? 'price_list.details.add_sekarang' : 'price_list.details.add', $product->id) }}"
                class="space-y-3">
                @csrf
                {{-- Searchable Komponen Select --}}
                <div class="relative">
                    <label class="block text-xs font-semibold mb-1">Pilih dari Komponen (opsional)</label>
                    <input type="text" id="komponen-search" placeholder="Ketik untuk cari komponen..."
                        class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm" autocomplete="off">
                    <input type="hidden" id="komponen-select" value="">
                    <div id="komponen-dropdown"
                        class="hidden absolute z-50 w-full mt-1 bg-white border border-slate-200 rounded-xl shadow-lg max-h-60 overflow-y-auto">
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-10 gap-2">
                    <div class="md:col-span-3">
                        <input name="nama" id="detail-nama" placeholder="Nama"
                            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm" required>
                    </div>
                    <div class="md:col-span-3">
                        <input name="spesifikasi" id="detail-spesifikasi" placeholder="Spesifikasi (opsional)"
                            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                    </div>
                    <div class="md:col-span-1">
                        <input name="qty" id="detail-qty" value="1" inputmode="decimal"
                            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm" required>
                    </div>
                    <div class="md:col-span-1">
                        <input name="satuan" id="detail-satuan" placeholder="Satuan"
                            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
                    </div>
                    <div class="md:col-span-2">
                        <input name="harga" id="detail-harga" value="0" inputmode="numeric"
                            title="{{ $sekarang ? 'Harga Sekarang' : 'Harga Origin' }}"
                            class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm rupiah-input"
                            required>
                    </div>

                    <div class="md:col-span-10 flex justify-end">
                        <button
                            class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">
                            Tambah Item
                        </button>
                    </div>
                </div>
            </form>

            <div id="details-wrap" class="mt-4">
                @include('price_list.partials.details_table', ['product' => $product, 'mode' => $sekarang ? 'sekarang' : 'origin'])
            </div>
        </div>

        <meta name="csrf-token" content="{{ csrf_token() }}">

        <script>
            const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            let komponenData = []
            const searchInput = document.getElementById('komponen-search')
            const dropdown = document.getElementById('komponen-dropdown')
            const hiddenSelect = document.getElementById('komponen-select')

            function formatRupiahDigits(digits) {
                if (!digits) return ''
                return digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
            }

            function bindRupiahInput(input) {
                if (!input || input.dataset.rupiahBound) return
                input.dataset.rupiahBound = '1'
                input.addEventListener('input', () => {
                    const digits = input.value.replace(/\D/g, '')
                    input.value = formatRupiahDigits(digits)
                })
                const initial = input.value.replace(/\D/g, '')
                input.value = formatRupiahDigits(initial)
            }

            function initRupiahInputs(root = document) {
                root.querySelectorAll('input.rupiah-input').forEach(bindRupiahInput)
            }

            function normalizeRupiahInputs(form) {
                if (!form) return
                form.querySelectorAll('input.rupiah-input').forEach(input => {
                    input.value = input.value.replace(/\D/g, '')
                })
            }

            async function saveDetailOrder() {
                const tbody = document.getElementById('detail-sortable')
                if (!tbody) return
                const ids = Array.from(tbody.querySelectorAll(':scope > .detail-row'))
                    .map(row => parseInt(row.dataset.detailId, 10))
                    .filter(Boolean)
                if (!ids.length) return

                const res = await fetch('{{ route("price_list.details.reorder", $product->id) }}', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: JSON.stringify({ ids })
                })

                if (!res.ok) {
                    const data = await res.json().catch(() => ({}))
                    alert(data.message || 'Gagal memperbarui urutan')
                }
            }

            function initDetailDragDrop() {
                const tbody = document.getElementById('detail-sortable')
                if (!tbody) return

                tbody.querySelectorAll('.detail-row').forEach(row => {
                    row.addEventListener('dragstart', (e) => {
                        e.dataTransfer.effectAllowed = 'move'
                        e.dataTransfer.setData('text/plain', row.dataset.detailId || '')
                        row.classList.add('opacity-50')
                    })
                    row.addEventListener('dragend', () => {
                        row.classList.remove('opacity-50')
                    })
                })

                tbody.addEventListener('dragover', (e) => {
                    e.preventDefault()
                    const dragging = tbody.querySelector('.detail-row.opacity-50')
                    if (!dragging) return
                    const after = Array.from(tbody.querySelectorAll('.detail-row'))
                        .find(el => {
                            const rect = el.getBoundingClientRect()
                            return e.clientY < rect.top + rect.height / 2
                        })
                    if (after) {
                        tbody.insertBefore(dragging, after)
                    } else {
                        tbody.appendChild(dragging)
                    }
                })

                tbody.addEventListener('drop', async (e) => {
                    e.preventDefault()
                    await saveDetailOrder()
                })
            }

            // Load komponen list on page load
            async function loadKomponen() {
                try {
                    const res = await fetch('{{ route('api.komponen.list') }}')
                    if (res.ok) {
                        komponenData = await res.json()
                        @unless ($sekarang)
                            // Komponen yang dihapus dari Origin (tanpa harga origin) tidak dipilih di sini.
                            komponenData = komponenData.filter(k => k.harga !== null)
                        @endunless
                    }
                } catch (e) {
                    console.error('Failed to load komponen:', e)
                }
            }
            loadKomponen()

            // Render dropdown items
            function renderDropdown(items) {
                dropdown.innerHTML = ''
                if (items.length === 0) {
                    dropdown.innerHTML = '<div class="px-3 py-2 text-sm text-slate-500">Tidak ditemukan</div>'
                    return
                }
                items.forEach(k => {
                    const div = document.createElement('div')
                    div.className = 'px-3 py-2 text-sm hover:bg-slate-100 cursor-pointer'
                    div.textContent = k.kode ? `[${k.kode}] ${k.nama}` : k.nama
                    div.dataset.id = k.id
                    div.addEventListener('click', () => selectKomponen(k))
                    dropdown.appendChild(div)
                })
            }

            // Select komponen and fill form
            function selectKomponen(k) {
                searchInput.value = k.kode ? `[${k.kode}] ${k.nama}` : k.nama
                hiddenSelect.value = k.id
                dropdown.classList.add('hidden')

                document.getElementById('detail-nama').value = k.nama || ''
                document.getElementById('detail-spesifikasi').value = k.spesifikasi || ''
                document.getElementById('detail-satuan').value = k.satuan || ''
                const hargaDigits = String(k.{{ $sekarang ? 'harga_sekarang' : 'harga' }} || 0).replace(/\D/g, '')
                document.getElementById('detail-harga').value = formatRupiahDigits(hargaDigits)
            }

            // Search input events
            searchInput.addEventListener('focus', () => {
                const q = searchInput.value.toLowerCase().trim()
                const filtered = komponenData.filter(k =>
                    k.nama.toLowerCase().includes(q) ||
                    (k.kode && k.kode.toLowerCase().includes(q))
                )
                renderDropdown(filtered)
                dropdown.classList.remove('hidden')
            })

            searchInput.addEventListener('input', () => {
                const q = searchInput.value.toLowerCase().trim()
                const filtered = komponenData.filter(k =>
                    k.nama.toLowerCase().includes(q) ||
                    (k.kode && k.kode.toLowerCase().includes(q))
                )
                renderDropdown(filtered)
                dropdown.classList.remove('hidden')
                hiddenSelect.value = '' // Reset selection when typing
            })

            // Close dropdown when clicking outside
            document.addEventListener('click', (e) => {
                if (!e.target.closest('#komponen-search') && !e.target.closest('#komponen-dropdown')) {
                    dropdown.classList.add('hidden')
                }
            })

            document.getElementById('add-detail-form').addEventListener('submit', async (e) => {
                e.preventDefault()
                const form = e.currentTarget
                const url = form.getAttribute('action')
                normalizeRupiahInputs(form)
                const fd = new FormData(form)

                const res = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: fd
                })

                if (!res.ok) return

                const html = await res.text()
                document.getElementById('details-wrap').innerHTML = html

                form.reset()
                document.getElementById('detail-qty').value = '1'
                document.getElementById('detail-harga').value = '0'
                searchInput.value = ''
                hiddenSelect.value = ''
                initRupiahInputs(form)
                initDetailDragDrop()
            })

            document.addEventListener('submit', async (e) => {
                const form = e.target
                if (!form.matches('.ajax-detail-form')) return

                e.preventDefault()

                const url = form.getAttribute('action')
                const m = (form.getAttribute('data-method') || 'POST').toUpperCase()
                normalizeRupiahInputs(form)
                const fd = new FormData(form)
                if (m !== 'POST') fd.append('_method', m)

                const res = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: fd
                })

                if (!res.ok) return

                const html = await res.text()
                document.getElementById('details-wrap').innerHTML = html
                initRupiahInputs(document.getElementById('details-wrap'))
                initDetailDragDrop()
            })

            initRupiahInputs()
            initDetailDragDrop()
        </script>


    </div>
@endsection
