@extends('layouts.app', ['title' => 'Detail Bundle'])

@section('content')
    <a data-bundle-back-link href="{{ route('price_list.sekarang') }}"
        class="mb-4 inline-flex items-center gap-2 text-sm font-semibold text-slate-600 transition hover:text-slate-900">
        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor"
            stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15.5 10H4.5m0 0 4-4m-4 4 4 4" />
        </svg>
        Kembali ke Bundle Sekarang
    </a>

    <div class="mb-5">
        <div class="text-xs text-slate-500">Bundle · Harga Sekarang</div>
        <h1 class="text-xl font-semibold">{{ $product->nama }}</h1>
        <div class="mt-1 text-sm text-slate-500">{{ $product->kode ?? '-' }}</div>
        <div class="mt-2 whitespace-pre-wrap text-sm text-slate-600">{{ $product->deskripsi }}</div>
        <div class="mt-3 text-sm font-semibold text-slate-800">Harga Satuan Bundle: Rp
            {{ number_format((int) $unitPrice, 0, ',', '.') }}</div>
        <div class="mt-1 text-xs text-slate-500">
            Hanya baca. Untuk mengubah item atau harga, buka tab Harga Origin lalu Edit.
        </div>
    </div>

    @include('price_list.partials.tabs', ['product' => $product])

    <div class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 font-semibold">Daftar Item Bundle</h2>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 border border-slate-200">
                    <tr>
                        <th class="px-3 py-2 text-left font-semibold">No</th>
                        <th class="px-3 py-2 text-left font-semibold">Nama</th>
                        <th class="px-3 py-2 text-right font-semibold">Qty</th>
                        <th class="px-3 py-2 text-left font-semibold">Satuan</th>
                        <th class="px-3 py-2 text-right font-semibold">Harga Origin</th>
                        <th class="px-3 py-2 text-right font-semibold">Harga Sekarang</th>
                        <th class="px-3 py-2 text-right font-semibold">Subtotal</th>
                    </tr>
                </thead>
                <tbody class="border border-slate-200 divide-y divide-slate-100">
                    @forelse($product->details as $d)
                        <tr data-detail-id="{{ $d->id }}">
                            <td class="px-3 py-2">{{ $d->urutan }}</td>
                            <td class="px-3 py-2">
                                <div class="font-semibold">{{ $d->nama }}</div>
                                @if ($d->spesifikasi)
                                    <div class="text-xs text-slate-500 mt-0.5 whitespace-pre-wrap">{{ $d->spesifikasi }}</div>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right">{{ number_format((float) $d->qty, 2, ',', '.') }}</td>
                            <td class="px-3 py-2">{{ $d->satuan }}</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap text-slate-500">Rp {{ number_format((int) $d->harga, 0, ',', '.') }}</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">Rp {{ number_format($d->hargaSekarang(), 0, ',', '.') }}</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap font-semibold">Rp {{ number_format($d->subtotalSekarang(), 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-3 py-6 text-center text-slate-500">Belum ada item.</td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($product->details->isNotEmpty())
                    <tfoot>
                        <tr class="border border-slate-200 bg-slate-50">
                            <td colspan="6" class="px-3 py-2 text-right font-semibold">Total Harga Sekarang</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap font-semibold">Rp {{ number_format($product->details->sum(fn ($d) => $d->subtotalSekarang()), 0, ',', '.') }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>
@endsection
