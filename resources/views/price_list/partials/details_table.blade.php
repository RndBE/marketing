{{--
    Tabel rincian di Edit Bundle. $mode 'origin' mengubah harga origin,
    'sekarang' mengubah harga Sekarang (dengan harga origin sebagai pembanding).
--}}
@php
    $sekarang = ($mode ?? 'origin') === 'sekarang';
    $bolehSekarang = (bool) auth()->user()?->hasPermission('view-harga-sekarang');
    $rp =fn ($n) => $n === null ? '-' : 'Rp ' . number_format((int) $n, 0, ',', '.');
    $subtotalBaris = function ($d) use ($sekarang) {
        if ($sekarang) {
            return $d->subtotalSekarang();
        }
        if ($d->harga === null) {
            return null;
        }
        $sub = (int) ($d->subtotal ?? 0);
        return $sub > 0 ? $sub : (int) round(((float) ($d->qty ?? 0)) * ((int) ($d->harga ?? 0)));
    };
    $unitPrice = $product->details->sum($subtotalBaris);
    $kolom = $sekarang ? 9 : 8;
    // Hapus di Origin hanya mengosongkan harga origin; di Sekarang menghapus dari keduanya.
    $teksHapus = $sekarang
        ? ' akan dihapus permanen dari Bundle Sekarang dan Bundle Origin.'
        : ($bolehSekarang ? ' akan dihapus dari Bundle Origin saja dan tetap ada di Bundle Sekarang.' : ' akan dihapus.');
@endphp

<div class="flex items-center justify-between mb-2">
    <div class="text-sm text-slate-700">
        {{ $sekarang ? 'Total Harga Sekarang' : 'Harga Satuan Bundle' }}: <span class="font-semibold">Rp {{ number_format($unitPrice, 0, ',', '.') }}</span>
    </div>
</div>

<div class="overflow-x-auto">
    <table class="min-w-full text-sm">
        <thead class="bg-slate-50 border border-slate-200">
            <tr>
                <th class="px-3 py-2 text-left font-semibold">No</th>
                <th class="px-3 py-2 text-left font-semibold">Nama</th>
                <th class="px-3 py-2 text-left font-semibold">Spesifikasi</th>
                <th class="px-3 py-2 text-right font-semibold">Qty</th>
                <th class="px-3 py-2 text-left font-semibold">Satuan</th>
                @if ($sekarang)
                    <th class="px-3 py-2 text-right font-semibold">Harga Origin</th>
                    <th class="px-3 py-2 text-right font-semibold">Harga Sekarang</th>
                @else
                    <th class="px-3 py-2 text-right font-semibold">Harga</th>
                @endif
                <th class="px-3 py-2 text-right font-semibold">Subtotal</th>
                <th class="px-3 py-2 text-right font-semibold">Aksi</th>
            </tr>
        </thead>

        <tbody class="border border-slate-200 divide-y divide-slate-100" id="detail-sortable">
            @forelse($product->details as $d)
                @php
                    $rowSub = $subtotalBaris($d);
                    $hargaHalaman = $sekarang ? $d->hargaSekarang() : $d->harga;
                @endphp

                {{-- VIEW ROW --}}
                <tr class="detail-row pl-detail-view-{{ $d->id }}" draggable="true" data-detail-id="{{ $d->id }}">
                    <td class="px-3 py-2 text-slate-500 text-xs">{{ $loop->iteration }}</td>
                    <td class="px-3 py-2">
                        <div class="font-semibold">{{ $d->nama }}</div>
                    </td>
                    <td class="px-3 py-2">
                        <div class="text-xs text-slate-600 whitespace-pre-wrap">{{ $d->spesifikasi }}</div>
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">{{ number_format((float) $d->qty, 2, ',', '.') }}
                    </td>
                    <td class="px-3 py-2 whitespace-nowrap">{{ $d->satuan }}</td>
                    @if ($sekarang)
                        <td class="px-3 py-2 text-right whitespace-nowrap text-slate-500">{{ $rp($d->harga) }}</td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">{{ $rp($d->hargaSekarang()) }}</td>
                    @else
                        <td class="px-3 py-2 text-right whitespace-nowrap">{{ $rp($d->harga) }}</td>
                    @endif
                    <td class="px-3 py-2 text-right font-semibold whitespace-nowrap">{{ $rp($rowSub) }}</td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">
                        <button type="button" onclick="plDetailEdit({{ $d->id }})"
                            class="cursor-pointer rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold hover:bg-slate-50">
                            Edit
                        </button>
                    </td>
                </tr>

                {{-- EDIT ROW --}}
                <tr class="pl-detail-edit-{{ $d->id }} hidden bg-slate-50">
                    <td class="px-2 py-2 text-slate-400 text-xs align-top pt-3">{{ $loop->iteration }}</td>
                    <td class="px-2 py-1.5" colspan="{{ $kolom - 3 }}">
                        <form class="ajax-detail-form" id="pl-detail-form-{{ $d->id }}"
                            action="{{ route($sekarang ? 'price_list.details.update_sekarang' : 'price_list.details.update', [$product->id, $d->id]) }}" method="POST"
                            data-method="PUT">
                            @csrf
                            <div class="flex flex-col gap-1.5">
                                <input name="nama" value="{{ $d->nama }}" placeholder="Nama"
                                    class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-sm focus:outline-none focus:ring-1 focus:ring-slate-400"
                                    required>
                                <textarea name="spesifikasi" rows="2" placeholder="Spesifikasi (opsional)"
                                    class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs text-slate-600 focus:outline-none focus:ring-1 focus:ring-slate-400">{{ $d->spesifikasi }}</textarea>
                                <div class="flex gap-1.5">
                                    <input name="qty" value="{{ $d->qty }}" placeholder="Qty"
                                        class="w-20 rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-sm focus:outline-none focus:ring-1 focus:ring-slate-400"
                                        required>
                                    <input name="satuan" value="{{ $d->satuan }}" placeholder="Satuan"
                                        class="w-24 rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-sm focus:outline-none focus:ring-1 focus:ring-slate-400">
                                    <input name="harga" value="{{ $hargaHalaman }}" placeholder="{{ $sekarang ? 'Harga Sekarang' : 'Harga Origin' }}" inputmode="numeric"
                                        class="flex-1 rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-sm rupiah-input focus:outline-none focus:ring-1 focus:ring-slate-400"
                                        required>
                                </div>
                            </div>
                        </form>
                    </td>
                    <td class="px-2 py-1.5 text-right font-semibold text-slate-400 whitespace-nowrap align-top pt-3">
                        {{ $rp($rowSub) }}
                    </td>
                    <td class="px-2 py-1.5 align-top whitespace-nowrap">
                        <div class="flex flex-col gap-1 items-end">
                            <button type="submit" form="pl-detail-form-{{ $d->id }}"
                                class="w-full rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-700">
                                Simpan
                            </button>
                            <button type="button" onclick="plDetailCancel({{ $d->id }})"
                                class="w-full rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold hover:bg-slate-50">
                                Batal
                            </button>
                            <form class="ajax-detail-form w-full"
                                action="{{ route($sekarang ? 'price_list.details.delete_sekarang' : 'price_list.details.delete', [$product->id, $d->id]) }}" method="POST"
                                data-method="DELETE" data-confirm-title="Hapus Item Bundle?"
                                data-confirm-delete="Item {{ $d->nama }}{{ $teksHapus }} Tindakan ini tidak dapat dibatalkan.">
                                @csrf
                                <button type="submit"
                                    class="w-full rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                                    Hapus
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $kolom }}" class="px-3 py-6 text-center text-slate-500">Belum ada item.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<script>
    // Re-init inline edit functions setiap kali partial ini di-render ulang via AJAX
    window.plDetailEdit = function (id) {
        document.querySelectorAll('.pl-detail-view-' + id).forEach(el => el.classList.add('hidden'));
        document.querySelectorAll('.pl-detail-edit-' + id).forEach(el => el.classList.remove('hidden'));
        const form = document.getElementById('pl-detail-form-' + id);
        if (form) {
            const namaInput = form.querySelector('input[name="nama"]');
            if (namaInput) namaInput.focus();
            // init rupiah input
            form.querySelectorAll('input.rupiah-input').forEach(inp => {
                if (inp.dataset.rupiahBound) return;
                inp.dataset.rupiahBound = '1';
                inp.addEventListener('input', () => {
                    const digits = inp.value.replace(/\D/g, '');
                    inp.value = digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                });
                const init = inp.value.replace(/\D/g, '');
                inp.value = init.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            });
        }
    };

    window.plDetailCancel = function (id) {
        document.querySelectorAll('.pl-detail-edit-' + id).forEach(el => el.classList.add('hidden'));
        document.querySelectorAll('.pl-detail-view-' + id).forEach(el => el.classList.remove('hidden'));
    };
</script>
