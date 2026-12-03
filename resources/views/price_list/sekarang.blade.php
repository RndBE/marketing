@extends('layouts.app', ['title' => 'Price List'])

@section('content')
    <div class="flex items-start justify-between gap-3 mb-5">
        <div>
            <h1 class="text-xl font-semibold">Bundle Sekarang</h1>
            <div class="text-sm text-slate-500">
                Harga Sekarang dipakai saat bundle dipilih di penawaran baru. Total Harga Origin hanya pembanding.
            </div>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('price_list.create', ['kembali' => 'sekarang']) }}"
                class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">
                Tambah Bundle
            </a>
        </div>
    </div>

    @include('price_list.partials.tabs')

    <form class="mb-4" method="GET">
        <div class="flex gap-2">
            <input name="q" value="{{ $q }}"
                class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                placeholder="Cari kode/nama...">
            <input type="hidden" name="per_page" value="{{ $perPage }}">
            <button
                class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold hover:bg-slate-50">Cari</button>
        </div>
    </form>

    <div class="rounded-2xl border border-slate-200 bg-white overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-4 py-3 text-center font-semibold w-16">Foto</th>
                    <th class="px-4 py-3 text-left font-semibold">Kode</th>
                    <th class="px-4 py-3 text-left font-semibold">Nama</th>
                    <th class="px-4 py-3 text-center font-semibold">Satuan</th>
                    <th class="px-4 py-3 text-right font-semibold">Total Harga Origin</th>
                    <th class="px-4 py-3 text-right font-semibold">Total Harga Sekarang</th>
                    <th class="px-4 py-3 text-center font-semibold">Aktif</th>
                    <th class="px-4 py-3 text-right font-semibold">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($data as $p)
                    @php $totalSekarang = $p->details->sum(fn ($d) => $d->subtotalSekarang()); @endphp
                    <tr data-bundle-id="{{ $p->id }}">
                        <td class="px-4 py-3 text-center">
                            @if ($p->foto)
                                <img src="{{ Storage::url($p->foto) }}" alt="{{ $p->nama }}"
                                    class="w-10 h-10 object-cover rounded-lg cursor-pointer hover:opacity-80 transition"
                                    onclick="openLightbox(this.src)">
                            @else
                                <span class="inline-flex w-10 h-10 items-center justify-center rounded-lg bg-slate-100 text-slate-400 text-xs">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $p->kode ?? '-' }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route('price_list.show_sekarang', $p->id) }}"
                                class="font-semibold hover:underline">{{ $p->nama }}</a>
                            @if ($p->deskripsi)
                                <div class="text-xs text-slate-500 mt-0.5 line-clamp-2">{{ $p->deskripsi }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-center">{{ $p->satuan }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap text-slate-500">Rp {{ number_format((int) ($p->details_sum_subtotal ?? 0), 0, ',', '.') }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap font-semibold">Rp {{ number_format((int) $totalSekarang, 0, ',', '.') }}</td>
                        <td class="px-4 py-3 text-center">
                            <span
                                class="inline-flex rounded-full px-2 py-1 text-xs font-semibold {{ $p->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' }}">
                                {{ $p->is_active ? 'Aktif' : 'Nonaktif' }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right">
                            <x-table-actions scope="bundle" menu-label="Buka aksi bundle">
                                <x-slot:primary>
                                    <a data-primary-action="detail" href="{{ route('price_list.show_sekarang', $p->id) }}"
                                        class="inline-flex items-center rounded-xl bg-slate-900 px-3 py-2 text-xs font-semibold text-white transition hover:bg-slate-800">
                                        Detail
                                    </a>
                                </x-slot:primary>

                                <a href="{{ route('price_list.edit_sekarang', $p->id) }}"
                                    class="rounded-lg px-3 py-2.5 text-left text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                    Edit
                                </a>
                                <form action="{{ route('price_list.destroy', $p->id) }}" method="POST"
                                    data-confirm-title="Hapus Bundle?"
                                    data-confirm-delete="Bundle {{ $p->nama }} akan dihapus secara permanen dari Bundle Origin dan Bundle Sekarang. Tindakan ini tidak dapat dibatalkan.">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="kembali" value="sekarang">
                                    <button type="submit"
                                        class="w-full rounded-lg px-3 py-2.5 text-left text-xs font-semibold text-rose-700 hover:bg-rose-50">
                                        Hapus
                                    </button>
                                </form>
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-10 text-center text-slate-500">Belum ada data.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4 flex items-center justify-between">
        <div class="flex items-center gap-2">
            <span class="text-xs text-slate-500">Tampilkan</span>
            <select onchange="window.location.href=this.value"
                class="rounded-lg border border-slate-200 bg-white pl-3 pr-8 py-1.5 text-xs focus:outline-none appearance-none min-w-[60px]">
                @foreach([10, 15, 25, 50, 100] as $pp)
                    <option value="{{ request()->fullUrlWithQuery(['per_page' => $pp, 'page' => 1]) }}"
                        {{ $perPage == $pp ? 'selected' : '' }}>{{ $pp }}</option>
                @endforeach
            </select>
            <span class="text-xs text-slate-500">per halaman</span>
        </div>
        <div>{{ $data->links() }}</div>
    </div>

    {{-- Lightbox Modal --}}
    <div id="lightboxModal" class="hidden fixed inset-0 z-50 bg-black/70 flex items-center justify-center"
        onclick="closeLightbox(event)">
        <div class="relative" onclick="event.stopPropagation()">
            <img id="lightboxImg" src="" class="max-w-[90vw] max-h-[85vh] rounded-xl shadow-2xl">
            <button onclick="closeLightbox()"
                class="absolute -top-3 -right-3 w-8 h-8 bg-white rounded-full shadow flex items-center justify-center text-slate-700 hover:bg-slate-100 text-lg font-bold">&times;</button>
        </div>
    </div>

    <script>
        function openLightbox(src) {
            document.getElementById('lightboxImg').src = src;
            document.getElementById('lightboxModal').classList.remove('hidden');
        }
        function closeLightbox(e) {
            if (!e || e.target.id === 'lightboxModal') document.getElementById('lightboxModal').classList.add('hidden');
        }
    </script>
@endsection
