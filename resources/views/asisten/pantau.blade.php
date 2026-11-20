@extends('layouts.app', ['title' => 'Pantau Asisten AI'])

@php
    $labelStatus = [
        'selesai' => ['Selesai', 'bg-emerald-100 text-emerald-700'],
        'konfirmasi' => ['Menunggu persetujuan', 'bg-amber-100 text-amber-700'],
        'lanjut' => ['Belum selesai', 'bg-slate-100 text-slate-600'],
    ];
@endphp

@section('content')
    <div class="space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h1 class="text-xl font-bold">Pantau Asisten AI</h1>
                <div class="text-sm text-slate-500">Percakapan semua pengguna dengan Asisten AI (hanya baca)</div>
            </div>
            <div class="text-sm text-slate-600">
                <span class="font-semibold text-slate-900">{{ number_format($jumlah['percakapan'], 0, ',', '.') }}</span> percakapan dari
                <span class="font-semibold text-slate-900">{{ number_format($jumlah['pengguna'], 0, ',', '.') }}</span> pengguna
            </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-4">
            <form method="GET" action="{{ route('asisten.pantau.index') }}" class="grid grid-cols-1 gap-3 md:grid-cols-5">
                <div class="md:col-span-2">
                    <label class="mb-1 block text-xs font-semibold text-slate-600">Cari</label>
                    <input type="text" name="q" value="{{ $filter['q'] ?? '' }}"
                        class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm" placeholder="Judul percakapan atau nama pengguna">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-600">Pengguna</label>
                    <select name="user_id" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                        <option value="">Semua</option>
                        @foreach ($pengguna as $u)
                            <option value="{{ $u->id }}" @selected((string) ($filter['user_id'] ?? '') === (string) $u->id)>{{ $u->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-600">Aktif dari</label>
                    <input type="date" name="dari" value="{{ $filter['dari'] ?? '' }}" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-600">Aktif sampai</label>
                    <input type="date" name="sampai" value="{{ $filter['sampai'] ?? '' }}" class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm">
                </div>
                <div class="flex items-center justify-end gap-2 md:col-span-5">
                    <a href="{{ route('asisten.pantau.index') }}"
                        class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Reset</a>
                    <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">Filter</button>
                </div>
            </form>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold text-slate-700">Pengguna</th>
                            <th class="px-4 py-3 text-left font-semibold text-slate-700">Percakapan</th>
                            <th class="px-4 py-3 text-center font-semibold text-slate-700">Pertanyaan</th>
                            <th class="px-4 py-3 text-left font-semibold text-slate-700">Penawaran dibuat</th>
                            <th class="px-4 py-3 text-left font-semibold text-slate-700">Status</th>
                            <th class="px-4 py-3 text-left font-semibold text-slate-700">Terakhir aktif</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($percakapan as $p)
                            @php [$status, $warna] = $labelStatus[$ringkas[$p->id]['status']] ?? [$ringkas[$p->id]['status'], 'bg-slate-100 text-slate-600']; @endphp
                            <tr class="align-top hover:bg-slate-50/60">
                                <td class="px-4 py-3">
                                    <div class="font-medium text-slate-800">{{ $p->user?->name ?? '-' }}</div>
                                    <div class="text-xs text-slate-500">{{ $p->user?->company?->code ?? '' }}</div>
                                </td>
                                <td class="min-w-[16rem] max-w-md px-4 py-3">
                                    <a href="{{ route('asisten.pantau.show', $p) }}" class="font-medium text-indigo-700 hover:underline">{{ $p->judul }}</a>
                                    <div class="text-xs text-slate-500">Mulai {{ $p->created_at->format('d/m/Y H:i') }}</div>
                                </td>
                                <td class="px-4 py-3 text-center tabular-nums text-slate-700">{{ $ringkas[$p->id]['pertanyaan'] }}</td>
                                <td class="px-4 py-3">
                                    @forelse ($ringkas[$p->id]['penawaran'] as $no)
                                        <span class="mb-1 inline-block rounded-md bg-emerald-50 px-2 py-0.5 font-mono text-xs text-emerald-700 ring-1 ring-emerald-200">{{ $no }}</span>
                                    @empty
                                        <span class="text-slate-400">-</span>
                                    @endforelse
                                </td>
                                <td class="px-4 py-3">
                                    <span class="whitespace-nowrap rounded-md px-2 py-1 text-xs font-semibold {{ $warna }}">{{ $status }}</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-slate-700">
                                    {{ $p->updated_at->format('d/m/Y H:i') }}
                                    <div class="text-xs text-slate-500">{{ $p->updated_at->diffForHumans() }}</div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-slate-500">Belum ada percakapan Asisten AI.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div>{{ $percakapan->links() }}</div>
    </div>
@endsection
