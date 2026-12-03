@extends('layouts.app')

@section('content')
    <div class="w-full">
        <div class="mb-3">
            <h1 class="text-xl font-bold">Komponen +{{ $persenNaik }}%</h1>
            <p class="mt-1 text-sm text-slate-500">
                Harga = harga Komponen Origin + {{ $persenNaik }}%, dibulatkan ke rupiah terdekat.
                Tampilan ini hanya baca; untuk mengubah harga, edit di Komponen Origin.
            </p>
        </div>

        @include('komponen.partials.tabs')

        <form method="GET" class="mb-4">
            <div class="flex gap-2">
                <input type="text" name="q" value="{{ $q }}" placeholder="Cari komponen..."
                    class="flex-1 rounded-xl border border-slate-300 focus:border-slate-500 focus:ring-slate-500 px-3 py-2 text-sm">
                <input type="hidden" name="per_page" value="{{ $perPage }}">
                <button class="rounded-xl bg-slate-900 text-white px-4 py-2 text-sm">Cari</button>
            </div>
        </form>

        <div class="bg-white rounded-xl shadow overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-center w-14">Foto</th>
                        <th class="px-4 py-3 text-left">Kode</th>
                        <th class="px-4 py-3 text-left">Nama</th>
                        <th class="px-4 py-3 text-left">Perusahaan</th>
                        <th class="px-4 py-3 text-left">Satuan</th>
                        <th class="px-4 py-3 text-right">Harga Origin</th>
                        <th class="px-4 py-3 text-right">Harga +{{ $persenNaik }}%</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    @forelse ($komponen as $k)
                        <tr data-komponen-id="{{ $k->id }}">
                            <td class="px-4 py-3 text-center">
                                @if ($k->foto)
                                    <img src="{{ Storage::url($k->foto) }}" alt="{{ $k->nama }}"
                                        class="w-10 h-10 object-cover rounded-lg cursor-pointer hover:opacity-80 transition"
                                        onclick="openLightbox(this.src)">
                                @else
                                    <span class="inline-flex w-10 h-10 items-center justify-center rounded-lg bg-slate-100 text-slate-400 text-xs">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                @if ($k->kode)
                                    <span class="px-2 py-1 bg-slate-100 rounded text-xs">{{ $k->kode }}</span>
                                @else
                                    <span class="text-slate-400">-</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-medium">{{ $k->nama }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ $k->company?->name ?? '-' }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ $k->satuan ?? '-' }}</td>
                            <td class="px-4 py-3 text-right text-slate-500 whitespace-nowrap">Rp {{ number_format($k->harga, 0, ',', '.') }}</td>
                            <td class="px-4 py-3 text-right font-semibold whitespace-nowrap">Rp {{ number_format($k->hargaNaik(), 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-6 text-center text-slate-500">Belum ada komponen aktif</td>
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
            <div>{{ $komponen->links() }}</div>
        </div>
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
