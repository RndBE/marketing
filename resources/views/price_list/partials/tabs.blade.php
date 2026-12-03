{{--
    Pindah antara harga Origin dan harga Sekarang.
    Di daftar bundle pencarian ikut dibawa; di detail bundle ($product diisi) tab
    menuju detail bundle yang sama.
    Hanya muncul untuk pemegang izin view-harga-sekarang; yang lain cukup melihat origin.
--}}
@if (auth()->user()?->hasPermission('view-harga-sekarang'))
@php
    if (isset($product)) {
        $tabBundle = [
            ['aktif' => 'price_list.show', 'href' => route('price_list.show', $product->id), 'label' => 'Harga Origin'],
            ['aktif' => 'price_list.show_sekarang', 'href' => route('price_list.show_sekarang', $product->id), 'label' => 'Harga Sekarang'],
        ];
    } else {
        $kueriTab = array_filter(['q' => request('q'), 'per_page' => request('per_page')]);
        $tabBundle = [
            ['aktif' => 'price_list.index', 'href' => route('price_list.index', $kueriTab), 'label' => 'Bundle Origin'],
            ['aktif' => 'price_list.sekarang', 'href' => route('price_list.sekarang', $kueriTab), 'label' => 'Bundle Sekarang'],
        ];
    }
@endphp
<div class="mb-4 inline-flex rounded-xl border border-slate-200 bg-white p-1 text-sm">
    @foreach ($tabBundle as $tab)
        <a href="{{ $tab['href'] }}"
            class="rounded-lg px-4 py-1.5 font-semibold {{ request()->routeIs($tab['aktif']) ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">
            {{ $tab['label'] }}
        </a>
    @endforeach
</div>
@endif
