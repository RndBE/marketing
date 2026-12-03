{{-- Pindah antara Komponen Origin dan Komponen +20%. Pencarian ikut dibawa. --}}
@php
    $tabKomponen = [
        ['route' => 'komponen.index', 'label' => 'Komponen Origin'],
        ['route' => 'komponen.naik', 'label' => 'Komponen +' . \App\Models\Komponen::PERSEN_NAIK . '%'],
    ];
    $kueriTab = array_filter(['q' => request('q'), 'per_page' => request('per_page')]);
@endphp
<div class="mb-4 inline-flex rounded-xl border border-slate-200 bg-white p-1 text-sm">
    @foreach ($tabKomponen as $tab)
        <a href="{{ route($tab['route'], $kueriTab) }}"
            class="rounded-lg px-4 py-1.5 font-semibold {{ request()->routeIs($tab['route']) ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">
            {{ $tab['label'] }}
        </a>
    @endforeach
</div>
