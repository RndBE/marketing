@extends('layouts.app', ['title' => 'Pantau Asisten AI'])

@php
    $labelStatus = [
        'selesai' => ['Selesai', 'bg-emerald-100 text-emerald-700'],
        'konfirmasi' => ['Menunggu persetujuan', 'bg-amber-100 text-amber-700'],
        'lanjut' => ['Belum selesai', 'bg-slate-100 text-slate-600'],
    ];
    [$status, $warna] = $labelStatus[$ringkas['status']] ?? [$ringkas['status'], 'bg-slate-100 text-slate-600'];
    $ikonLangkah = [
        'ok' => 'ri-checkbox-circle-fill text-emerald-600',
        'gagal' => 'ri-close-circle-fill text-rose-500',
        'batal' => 'ri-indeterminate-circle-line text-slate-400',
        'jalan' => 'ri-time-line text-slate-400',
    ];
    $lama = fn (int $s) => $s < 60 ? "{$s} dtk" : intdiv($s, 60).' mnt '.($s % 60).' dtk';
@endphp

@section('content')
    <div class="mx-auto max-w-3xl space-y-4">
        <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('asisten.pantau.index') }}"
            class="inline-flex items-center gap-1 text-sm font-medium text-slate-500 hover:text-slate-800">
            <i class="ri-arrow-left-line"></i> Kembali
        </a>

        <div class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="text-lg font-bold text-slate-900">{{ $percakapan->judul }}</h1>
                    <div class="mt-0.5 text-sm text-slate-600">
                        {{ $percakapan->user?->name ?? '-' }}
                        @if ($percakapan->user?->company)
                            <span class="text-slate-400">· {{ $percakapan->user->company->code }}</span>
                        @endif
                    </div>
                </div>
                <span class="whitespace-nowrap rounded-md px-2 py-1 text-xs font-semibold {{ $warna }}">{{ $status }}</span>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-3 border-t border-slate-100 pt-3 text-xs sm:grid-cols-4">
                <div>
                    <dt class="text-slate-500">Mulai</dt>
                    <dd class="font-medium text-slate-800">{{ $percakapan->created_at->format('d/m/Y H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Terakhir aktif</dt>
                    <dd class="font-medium text-slate-800">{{ $percakapan->updated_at->format('d/m/Y H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Pertanyaan</dt>
                    <dd class="font-medium text-slate-800">{{ $ringkas['pertanyaan'] }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Penawaran dibuat</dt>
                    <dd class="font-mono font-medium text-slate-800">{{ implode(', ', $ringkas['penawaran']) ?: '-' }}</dd>
                </div>
            </dl>
        </div>

        <div class="space-y-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
            @forelse ($item as $it)
                @if ($it['jenis'] === 'user')
                    <div class="flex flex-col items-end gap-1">
                        <div class="w-fit max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-slate-900 px-3.5 py-2.5 text-sm text-white">{{ $it['teks'] }}</div>
                        <div class="px-1 text-[11px] text-slate-400">{{ $percakapan->user?->name }}{{ $it['jam'] ? ' · '.$it['jam'] : '' }}</div>
                    </div>
                @else
                    <div class="space-y-2.5">
                        <div class="flex items-center gap-1.5 px-1">
                            <i class="ri-sparkling-2-fill text-indigo-600"></i>
                            <span class="text-sm font-semibold text-indigo-700">Asisten AI</span>
                            <span class="text-[11px] text-slate-400">{{ $it['jam'] }}</span>
                        </div>

                        @if ($it['langkah'])
                            <details class="group px-1">
                                <summary class="flex w-fit cursor-pointer list-none items-center gap-1.5 text-xs font-semibold text-slate-500 hover:text-slate-800 [&::-webkit-details-marker]:hidden">
                                    <i class="ri-checkbox-circle-fill text-emerald-600"></i>
                                    {{ count($it['langkah']) }} langkah pengambilan data{{ $it['durasi'] ? ' · '.$lama($it['durasi']) : '' }}
                                    <i class="ri-arrow-down-s-line transition group-open:rotate-180"></i>
                                </summary>
                                <ol class="mt-2 space-y-1.5 border-l-2 border-slate-200 pl-3">
                                    @foreach ($it['langkah'] as $l)
                                        <li class="flex items-start gap-2 text-[13px] leading-5 text-slate-600">
                                            <i class="mt-0.5 {{ $ikonLangkah[$l['status']] ?? $ikonLangkah['jalan'] }}"></i>
                                            <span>{{ $l['label'] }}@if ($l['detail'])<span class="text-slate-400"> “{{ $l['detail'] }}”</span>@endif</span>
                                        </li>
                                    @endforeach
                                </ol>
                            </details>
                        @endif

                        @foreach ($it['blok'] as $b)
                            @if ($b['jenis'] === 'teks')
                                {{-- HTML dari markdown yang sudah di-escape server (AsistenAi::markdown) --}}
                                <div class="asisten-md rounded-2xl rounded-tl-md bg-white px-3.5 py-2.5 text-sm leading-relaxed text-slate-700 shadow-sm ring-1 ring-slate-200">{!! $b['html'] !!}</div>
                            @elseif ($b['jenis'] === 'konfirmasi')
                                <div class="rounded-2xl border border-amber-200 bg-amber-50 p-3.5">
                                    <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-amber-700">
                                        <i class="ri-file-list-3-line text-sm"></i> Draft penawaran · menunggu persetujuan pengguna
                                    </div>
                                    <div class="mt-1.5 text-sm font-semibold text-slate-900">{{ $b['draft']['judul'] }}</div>
                                    @if ($b['draft']['instansi'])
                                        <div class="text-xs text-slate-600">{{ $b['draft']['instansi'] }}</div>
                                    @endif
                                    <ul class="mt-2 space-y-1 border-t border-amber-200/70 pt-2 text-xs text-slate-700">
                                        @foreach ($b['draft']['items'] as $baris)
                                            <li class="flex justify-between gap-3">
                                                <span class="min-w-0 truncate">{{ $baris['judul'] }}</span>
                                                <span class="shrink-0 tabular-nums text-slate-500">{{ $baris['qty'] }} {{ $baris['satuan'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @elseif ($b['jenis'] === 'penawaran')
                                <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 p-3.5">
                                    <div>
                                        <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-emerald-700">
                                            <i class="ri-checkbox-circle-fill text-sm"></i> Penawaran dibuat
                                        </div>
                                        <div class="mt-1 font-mono text-sm font-semibold text-slate-900">{{ $b['no_dokumen'] }}</div>
                                        <div class="text-xs text-slate-600">{{ $b['status'] ?? '' }} · Rp {{ number_format((int) ($b['total'] ?? 0), 0, ',', '.') }}</div>
                                    </div>
                                    <a href="{{ $b['url'] }}" class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 px-3 py-2 text-sm font-semibold text-white hover:bg-slate-800">
                                        <i class="ri-external-link-line"></i> Buka
                                    </a>
                                </div>
                            @endif
                        @endforeach
                    </div>
                @endif
            @empty
                <div class="py-6 text-center text-sm text-slate-500">Percakapan ini belum berisi pesan.</div>
            @endforelse
        </div>
    </div>
@endsection
