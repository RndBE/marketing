<!doctype html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <title>{{ $docNo }}</title>
    <style>
        @page {
            margin: 10mm;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 11px;
            color: #111;
            line-height: 1.35
        }

        .page-content {
            box-sizing: border-box;
        }


        .page-break {
            page-break-after: always
        }

        /* Jaga tiap baris tabel tidak terpotong di tengah saat ganti halaman.
           dompdf mensyaratkan satu <tr> muat utuh dalam satu halaman. */
        tr {
            page-break-inside: avoid;
        }

        .muted {
            color: #555
        }

        .h1 {
            font-size: 18px;
            font-weight: 700;
            margin: 0 0 6px
        }

        .h2 {
            font-size: 13px;
            font-weight: 700;
            margin: 0 0 6px
        }

        table {
            width: 100%;
            border-collapse: collapse
        }

        th,
        td {
            border: 1px solid black;
            padding-top: 7px;
            padding-bottom: 7px;
            padding-right: 3px;
            padding-left: 3px;
            vertical-align: top
        }

        th {
            background: #65D1F2
        }

        ol {
            margin: 0;

            padding-left: 18px
        }

        li {
            margin: 0 0 4px 0
        }

        .tight {
            margin: 0
        }

        thead th {
            text-align: center;
            vertical-align: middle;
        }

        thead th,
        tbody td {
            padding-top: 1px !important;
            padding-bottom: 1px !important;
        }

        .item-heading.has-details td {
            border-bottom: 0;
        }

        .item-detail-row td {
            border-top: 0;
            border-bottom: 0;
        }

        .item-detail-last td {
            border-bottom: 1px solid black;
        }

        .item-detail-empty {
            color: transparent;
        }

        .item-detail-text {
            padding-left: 12px;
            text-indent: -10px;
        }

        .item-detail-price {
            font-size: 10px;
            white-space: nowrap;
        }

        /* Tabel dalam pemisah "Rp" dan angkanya. Selektor turunan tabel item
           (th, td dan .item-detail-last td) ikut kena sel tabel dalam ini, dan pada
           border-collapse dompdf garisnya tetap tergambar walau tiap sel sudah diberi
           border:none inline — jadi jadinya garis mirip underline di bawah angka.
           Dipaksa nol lewat kelas sendiri supaya kotak ringkasan total tidak ikut hilang. */
        .price-inline,
        .price-inline tr,
        .price-inline td {
            border: 0 !important;
        }

        .item-page-break-row td {
            border: 0;
            border-top: 1px solid black;
            height: 0;
            line-height: 0;
            font-size: 0;
            padding: 0 !important;
            page-break-after: always;
        }
    </style>
</head>

<body>
    @php
        $cover = $penawaran->cover;
        $valid = $penawaran->validity;
        // Harga detail bermarkup baru dipakai di mode pricelist_total (layout pricelist
        // yang memuat ringkasan total). Mode pricelist murni masih mencetak harga modal
        // apa adanya sampai perubahan ini diputuskan untuk dipakai di sana juga.
        $detailPriceUsesMarkup = ($pricelistMode ?? false) && ($showTotalSummary ?? true);
        $grand = $penawaran->calcItemsSubtotal();
        $discountAmount = $penawaran->calcDiscountAmount();
        $discountType = $penawaran->discount_type ?? 'percent';
        $discountValue = (float) ($penawaran->discount_value ?? 0);
        $discountLabel =
            $discountType === 'percent'
                ? rtrim(rtrim(number_format($discountValue, 2, ',', '.'), '0'), ',') . '%'
                : 'Rp ' . number_format((int) round($discountValue), 0, ',', '.');
        $dpp = $penawaran->calcDppTotal();
        $taxAmount = $penawaran->calcTaxAmount();
        $grandTotal = $penawaran->calcGrandTotal();
        // Kolom "Diskon" per item hanya muncul bila memang ada item yang didiskon,
        // supaya penawaran tanpa diskon tetap memakai layout tabel yang lama.
        $hasItemDiscount = $penawaran->items->contains(
            fn($item) => $item->discount_enabled && (int) $item->calcDiscountAmount() > 0,
        );
        $itemDiscountLabel = function ($item): string {
            $value = (float) ($item->discount_value ?? 0);

            return ($item->discount_type ?? 'percent') === 'percent'
                ? rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',') . '%'
                : 'Rp ' . number_format((int) round($value), 0, ',', '.');
        };
        $hasTerms = $penawaran->terms && $penawaran->terms->count();
        $pdfImageDataUri = function (?string $path): ?string {
            if (!$path) {
                return null;
            }

            $cleanPath = ltrim((string) $path, '/');
            $normalizedPath = preg_replace('#^(public|storage)/#', '', $cleanPath);
            $candidates = array_values(
                array_unique(
                    array_filter([
                        $cleanPath,
                        $normalizedPath,
                    ]),
                ),
            );

            foreach ($candidates as $candidate) {
                if (\Illuminate\Support\Facades\Storage::disk('public')->exists($candidate)) {
                    $filePath = \Illuminate\Support\Facades\Storage::disk('public')->path($candidate);
                } else {
                    $filePath = null;
                    foreach ([public_path('storage/' . $candidate), storage_path('app/public/' . $candidate)] as $fallbackPath) {
                        if (is_file($fallbackPath)) {
                            $filePath = $fallbackPath;
                            break;
                        }
                    }
                }

                if (!$filePath || !is_file($filePath)) {
                    continue;
                }

                $content = @file_get_contents($filePath);
                if ($content === false) {
                    continue;
                }

                $mime = function_exists('mime_content_type') ? mime_content_type($filePath) : null;
                $mime = $mime ?: 'image/png';

                return 'data:' . $mime . ';base64,' . base64_encode($content);
            }

            return asset('storage/' . $normalizedPath);
        };
        $fallbackSignature = (object) [
            'nama' => $penawaran->user?->name,
            'jabatan' => $penawaran->user?->roles?->pluck('name')->implode(', ') ?: 'Staff',
            'kota' => 'Sleman',
            'ttd_path' => $penawaran->user?->ttd,
        ];
        $signatureRows =
            $penawaran->signatures && $penawaran->signatures->count()
                ? $penawaran->signatures
                : collect([$fallbackSignature])->filter(fn($signature) => !empty($signature->nama));
        $hasWideSignature = $signatureRows->contains(
            fn($signature) => strcasecmp(trim((string) ($signature->nama ?? '')), 'Dewi Setiawati') === 0,
        );
        $detailLabel = function (int $index): string {
            $label = '';
            $number = $index + 1;

            while ($number > 0) {
                $number--;
                $label = chr(97 + ($number % 26)) . $label;
                $number = intdiv($number, 26);
            }

            return $label;
        };
        $detailRowUnits = function ($detail): int {
            $text = trim((string) ($detail->nama ?? '') . ' ' . (string) ($detail->spesifikasi ?? ''));
            $text = preg_replace('/\s+/', ' ', $text);

            return max(1, (int) ceil(mb_strlen($text) / 90));
        };
    @endphp

    @include('documents.partials.penawaran_cover', [
        'penawaran' => $penawaran,
        'cover' => $cover,
        'kop' => $kop,
    ])

    <div class="page-content">
        <table style="width:100%; border-collapse:collapse; border:0; margin:0;">
            <tr>
                <td style="width:180px; border:0 !important; padding:0 !important; vertical-align:middle;">
                    <img src="{{ $kop['logo'] }}" style="width:170px; height:auto; display:block;">
                </td>
                <td style="border:0 !important; padding:0 0 0 12px !important; vertical-align:top;">
                    <div style="font-size:14px; font-weight:700; line-height:1.1; margin:0;">
                        {{ $kop['nama'] }}
                    </div>
                    <div style="font-size:11px; line-height:1.25; margin-top:4px;">
                        {{ $kop['alamat'] }}
                    </div>
                    <div style="font-size:11px; line-height:1.25; margin-top:2px;">
                        Telepon: {{ $kop['telp'] }}
                    </div>
                    <div style="font-size:11px; line-height:1.25; margin-top:2px;">
                        Email : {{ $kop['email'] }}
                    </div>
                </td>
            </tr>
        </table>

        <div style="border-top:2px solid #111; margin-top:8px;"></div>
        <div style="border-top:1px solid #111; margin-top:2px; margin-bottom:10px;"></div>
        <h3 style="text-align: center">{{ $penawaran->judul }}</h3>
        <table
            style="width:100%; margin:0 auto 10px auto; border-collapse:collapse; font-size:12px; line-height:1.2; border:0;">
            <tr>
                <td style="width:60%; vertical-align:top; padding:0; border:0;">
                    <table style="width:100%; border-collapse:collapse; border:0;">
                        <tr>
                            <td style="width:90px; padding:0 8px 2px 0; border:0;">Kepada</td>
                            <td style="width:10px; padding:0 8px 2px 0; border:0;">:</td>
                            <td style="padding:0 0 2px 0; border:0;">
                                <strong>{{ $penawaran->instansi_tujuan ?? ($penawaran->pic?->instansi ?? '-') }}</strong>
                            </td>
                        </tr>
                        <tr>
                            <td style="width:90px; padding:0 8px 2px 0; border:0;">PIC</td>
                            <td style="width:10px; padding:0 8px 2px 0; border:0;">:</td>
                            <td style="padding:0 0 2px 0; border:0;">
                                <strong>
                                    {{ trim(($penawaran->pic?->honorific ? $penawaran->pic->honorific . ' ' : '') . ($penawaran->pic?->nama ?? '-')) }}
                                    @if ($penawaran->pic?->no_hp)
                                        / {{ $penawaran->pic->no_hp }}
                                    @endif
                                </strong>
                            </td>
                        </tr>

                        <tr>
                            <td style="padding:0 8px 2px 0; border:0;">Pekerjaan</td>
                            <td style="padding:0 8px 2px 0; border:0;">:</td>
                            <td style="padding:0 0 2px 0; border:0;">
                                {{ $penawaran->nama_pekerjaan ?? '-' }}
                            </td>
                        </tr>

                    </table>
                </td>

                <td style="width:40%; vertical-align:top; padding:0; border:0;">
                    <table style="width:100%; border-collapse:collapse; border:0;">
                        <tr>
                            <td style="width:110px; padding:0 8px 2px 0; text-align:right; border:0;">No. Penawaran</td>
                            <td style="width:10px; padding:0 8px 2px 0; text-align:right; border:0;">:</td>
                            <td style="padding:0 0 2px 0; text-align:left; border:0;">
                                <strong>{{ $docNo }}</strong>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:0 8px 0 0; text-align:right; border:0;">Tanggal</td>
                            <td style="padding:0 8px 0 0; text-align:right; border:0;">:</td>
                            <td style="padding:0; text-align:left; border:0;">
                                {{ $penawaran->tanggal_penawaran
                                    ? $penawaran->tanggal_penawaran->locale('id')->isoFormat('dddd D MMMM YYYY')
                                    : $penawaran->created_at->locale('id')->isoFormat('dddd D MMMM YYYY') }}

                            </td>
                        </tr>
                        <tr>
                            <td style="padding:0 8px 0 0; text-align:right; border:0;">Lokasi</td>
                            <td style="padding:0 8px 0 0; text-align:right; border:0;">:</td>
                            <td style="padding:0; text-align:left; border:0;">
                                {{ $penawaran->lokasi_pekerjaan ?? '-' }}
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>




        <table class="item-table" style="margin-top:8px;width:100%;border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="width:5%" class="right" rowspan="2">NO</th>
                    <th style="width:{{ $hasItemDiscount ? '50%' : '60%' }}" rowspan="2">ITEM DAN URAIAN SPESIFIKASI
                        PEKERJAAN</th>
                    <th style="width:{{ $hasItemDiscount ? '12%' : '15%' }}" rowspan="2">VOLUME/SATUAN</th>
                    <th style="width:{{ $hasItemDiscount ? '33%' : '20%' }}"
                        colspan="{{ $hasItemDiscount ? 3 : 2 }}" class="right">Harga</th>
                </tr>
                <tr>
                    <th class="right" style="width:12%">Satuan</th>
                    @if ($hasItemDiscount)
                        <th class="right" style="width:9%">Diskon</th>
                    @endif
                    <th class="right" style="width:12%">Total</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $grand = 0;
                    $grossItemsTotal = 0;
                    $itemDiscountTotal = 0;
                    $itemDiscountPercentTotal = 0;
                    $itemDiscountFixedTotal = 0;
                    $itemTablePageUnits = 0;
                    $itemTablePageLimit = 34;
                    $itemTableNextPageLimit = 47;
                    $itemTableHasRows = false;
                    $itemBreakBeforeRow = function (int $rowUnits) use (
                        &$itemTablePageUnits,
                        &$itemTablePageLimit,
                        $itemTableNextPageLimit,
                        &$itemTableHasRows
                    ): bool {
                        if ($itemTableHasRows && $itemTablePageUnits + $rowUnits > $itemTablePageLimit) {
                            $itemTablePageUnits = 0;
                            $itemTablePageLimit = $itemTableNextPageLimit;

                            return true;
                        }

                        return false;
                    };
                    $itemRegisterRow = function (int $rowUnits) use (&$itemTablePageUnits, &$itemTableHasRows): void {
                        $itemTablePageUnits += $rowUnits;
                        $itemTableHasRows = true;
                    };
                @endphp

                @foreach ($penawaran->items as $i => $item)
                    @php
                        $detailCount = $item->details ? $item->details->count() : 0;
                        $volume = $item->resolvedQty();
                        $itemMarkup = $item->resolvedMarkup();
                        $totalItem = $item->calcSubtotal();
                        $hargaSatuanBundle = $item->calcUnitSubtotal();
                        $itemDetailsHaveAmount =
                            $item->details &&
                            $item->details->contains(
                                fn($detail) => (int) ($detail->harga ?? 0) > 0 || (int) $detail->calcSubtotal() > 0,
                            );
                        $showItemAmount = !($pricelistMode ?? false) || !$itemDetailsHaveAmount;
                        $itemDiscountAmount = (int) $item->calcDiscountAmount();
                        $itemHasDiscount = $item->discount_enabled && $itemDiscountAmount > 0;
                        $itemDiscountIsPercent = $itemHasDiscount && ($item->discount_type ?? 'percent') === 'percent';
                        // Diskon persen memakai dua baris (persentase + rupiahnya), jadi baris
                        // itemnya satu satuan lebih tinggi untuk perhitungan page break.
                        $itemHeadingUnits =
                            2 +
                            (!empty($item->catatan) ? max(1, (int) ceil(mb_strlen($item->catatan) / 90)) : 0) +
                            ($itemDiscountIsPercent ? 1 : 0);
                        $itemUsesManualPageBreaks =
                            $item->details &&
                            $item->details->max(fn($detail) => $detailRowUnits($detail)) >= 4;

                        $grand += $totalItem;
                        $grossItemsTotal += $item->calcRawSubtotal();
                        $itemDiscountTotal += $itemDiscountAmount;
                        if ($itemDiscountIsPercent) {
                            $itemDiscountPercentTotal += $itemDiscountAmount;
                        } else {
                            $itemDiscountFixedTotal += $itemDiscountAmount;
                        }
                    @endphp

                    {{-- Kalau detail pertama diperkirakan tidak muat, pemisah halaman dipasang
                         sebelum heading item (bersama detail pertamanya), bukan di antara
                         heading dan detail. Perkiraannya bisa meleset dari tinggi render asli;
                         di batas antar item garisnya menyatu dengan garis item sebelumnya,
                         sedangkan di tengah item garisnya tampak sebagai garis nyasar. --}}
                    @if ($itemUsesManualPageBreaks && $detailCount && $itemBreakBeforeRow($itemHeadingUnits + $detailRowUnits($item->details->first())))
                        <tr class="item-page-break-row">
                            <td colspan="{{ $hasItemDiscount ? 6 : 5 }}">&nbsp;</td>
                        </tr>
                    @endif

                    <tr class="item-heading {{ $detailCount ? 'has-details' : '' }}">
                        <td class="right" style="text-align: center;margin-bottom:0px">{{ $i + 1 }}</td>

                        <td>
                            <div style="padding-left:2px;padding-right:2px"><strong>{{ $item->judul }}</strong></div>

                            @if (!empty($item->catatan))
                                <div class="muted" style="margin-top:4px;text-align:left">
                                    {{ $item->catatan }}
                                </div>
                            @endif

                            @unless ($detailCount)
                                <div class="muted">-</div>
                            @endunless
                        </td>

                        <td style="text-align:center;white-space:nowrap">
                            {{-- Mode pricelist_volume: volume/satuan item tetap dicetak seperti mode
                                 full walau harganya dipindah ke baris detail. --}}
                            @if ($showItemAmount || ($volumeLikeFull ?? false))
                                {{ number_format($volume, 0, ',', '.') }} {{ $item->satuan ?? 'ls' }}
                            @else
                                <span class="item-detail-empty">&nbsp;</span>
                            @endif
                        </td>

                        <td class="right" style="white-space:nowrap">
                            {{-- Mode pricelist: kolom Satuan tetap ada, isinya tidak dicetak. --}}
                            @if ($showItemAmount && !($pricelistMode ?? false))
                                <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                    <tr style="border:none">
                                        <td align="left" style="border:none">Rp</td>
                                        <td align="right" style="border:none">
                                            {{ number_format((int) $hargaSatuanBundle, 0, ',', '.') }}</td>
                                    </tr>
                                </table>
                            @else
                                <span class="item-detail-empty">&nbsp;</span>
                            @endif
                        </td>

                        @if ($hasItemDiscount)
                            <td class="right" style="white-space:nowrap">
                                @if (!$showItemAmount)
                                    <span class="item-detail-empty">&nbsp;</span>
                                @elseif ($itemDiscountIsPercent)
                                    {{-- Persentase jadi nilai utama, rupiahnya keterangan kecil di bawahnya.
                                         Baris pertama memakai tabel dalam seperti kolom Harga Satuan dan
                                         Total; dompdf menempatkan <div> sedikit lebih rendah dari <table>,
                                         jadi strukturnya harus sama agar tingginya sejajar. --}}
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="center" style="border:none">
                                                {{ $itemDiscountLabel($item) }}</td>
                                        </tr>
                                    </table>
                                    <div class="muted" style="font-size:9px;text-align:center;line-height:1.15">
                                        Rp {{ number_format($itemDiscountAmount, 0, ',', '.') }}
                                    </div>
                                @elseif ($itemHasDiscount)
                                    {{-- Diskon nominal dipisah "Rp" dan angkanya persis seperti kolom
                                         Harga Satuan dan Total supaya sejajar antar kolom. --}}
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none">Rp</td>
                                            <td align="right" style="border:none">
                                                {{ number_format($itemDiscountAmount, 0, ',', '.') }}</td>
                                        </tr>
                                    </table>
                                @else
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="center" class="muted" style="border:none">-</td>
                                        </tr>
                                    </table>
                                @endif
                            </td>
                        @endif

                        <td class="right" style="white-space:nowrap">
                            @if ($showItemAmount)
                                <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                    <tr style="border:none">
                                        <td align="left" style="border:none">Rp</td>
                                        <td align="right" style="border:none">
                                            {{ number_format((int) $totalItem, 0, ',', '.') }}</td>
                                    </tr>
                                </table>
                            @else
                                <span class="item-detail-empty">&nbsp;</span>
                            @endif
                        </td>
                    </tr>
                    @php $itemRegisterRow($itemHeadingUnits); @endphp

                    @foreach ($item->details as $detailIndex => $d)
                        @php
                            $currentDetailUnits = $detailRowUnits($d);
                            $detailQty = (float) ($d->qty ?? 0);
                            // Di mode pricelist_total harga yang tampil sudah termasuk markup
                            // detail dan markup item, jadi harga satuan x qty tetap sama dengan
                            // subtotal dan jumlah semua detail sama dengan harga satuan bundle.
                            $detailPrice = $detailPriceUsesMarkup
                                ? (int) round($d->calcUnitPrice() * $itemMarkup)
                                : (int) ($d->harga ?? 0);
                            $detailSubtotal = $detailPriceUsesMarkup
                                ? (int) round($d->calcSubtotal() * $itemMarkup)
                                : (int) $d->calcSubtotal();
                            $showDetailAmount = ($pricelistMode ?? false) && ($detailPrice > 0 || $detailSubtotal > 0);
                        @endphp
                        @if ($itemUsesManualPageBreaks && $detailIndex > 0 && $itemBreakBeforeRow($currentDetailUnits))
                            <tr class="item-page-break-row">
                                <td colspan="{{ $hasItemDiscount ? 6 : 5 }}">&nbsp;</td>
                            </tr>
                        @endif
                        <tr class="item-detail-row {{ $loop->last ? 'item-detail-last' : '' }}">
                            <td class="item-detail-empty">&nbsp;</td>
                            <td>
                                <div class="tight item-detail-text">
                                    {{ $detailLabel($detailIndex) }}.
                                    {{ $d->nama }}
                                    @if (!empty($d->spesifikasi))
                                        <span class="muted"> - {{ $d->spesifikasi }}</span>
                                    @endif
                                </div>
                            </td>
                            <td style="text-align:center;white-space:nowrap">
                                @if ($showDetailAmount && $detailQty > 0 && !($volumeLikeFull ?? false))
                                    {{ number_format($detailQty, 0, ',', '.') }} {{ $d->satuan ?? '' }}
                                @else
                                    <span class="item-detail-empty">&nbsp;</span>
                                @endif
                            </td>
                            <td class="right item-detail-price">
                                @if ($showDetailAmount)
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none">Rp</td>
                                            <td align="right" style="border:none">
                                                {{ number_format($detailPrice, 0, ',', '.') }}</td>
                                        </tr>
                                    </table>
                                @else
                                    <span class="item-detail-empty">&nbsp;</span>
                                @endif
                            </td>
                            @if ($hasItemDiscount)
                                <td class="right item-detail-price">
                                    <span class="item-detail-empty">&nbsp;</span>
                                </td>
                            @endif
                            <td class="right item-detail-price">
                                @if ($showDetailAmount)
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none">Rp</td>
                                            <td align="right" style="border:none">
                                                {{ number_format($detailSubtotal, 0, ',', '.') }}</td>
                                        </tr>
                                    </table>
                                @else
                                    <span class="item-detail-empty">&nbsp;</span>
                                @endif
                            </td>
                        </tr>
                        @php $itemRegisterRow($currentDetailUnits); @endphp
                    @endforeach
                @endforeach
            </tbody>
        </table>

        {{-- Ringkasan total: dikeluarkan dari tabel item dan dibungkus dalam satu baris tabel.
             dompdf tidak memecah satu <tr> antar halaman, jadi seluruh blok total pindah utuh
             ke halaman berikutnya bila tidak muat — tanpa header biru tabel item ikut terulang. --}}
        @php
            $hargaSebelumPajak = max(0, (int) $grand - (int) $discountAmount);
            $hasGlobalDiscount = $penawaran->discount_enabled && $discountAmount > 0;
            $hasAnyDiscount = $itemDiscountTotal > 0 || $hasGlobalDiscount;
            // Baris pertama menampilkan harga kotor supaya potongannya bisa direkonsiliasi
            // pembaca: harga - diskon item - diskon tambahan = harga sebelum pajak.
            $hargaBaris1 = $hasAnyDiscount ? (int) $grossItemsTotal : (int) $grand;
            $labelBaris1 = $hasAnyDiscount
                ? 'Harga Sebelum Diskon'
                : (!$penawaran->tax_enabled ? 'Harga belum termasuk PPN' : 'Harga');
            $labelSetelahDiskon = $penawaran->tax_enabled
                ? 'Harga Sebelum Pajak'
                : 'Harga Setelah Diskon (belum termasuk PPN)';
            // Dokumen yang cuma pakai diskon global tetap memakai label lama "Diskon".
            $labelDiskonGlobal = $itemDiscountTotal > 0 ? 'Diskon Tambahan' : 'Diskon';
            // Konvensi perusahaan: diskon alat dipakai dalam bentuk nominal, diskon
            // instalasi dalam bentuk persen. Label mengikuti tipe diskon yang tersimpan.
            $itemDiscountRows = array_values(
                array_filter([
                    $itemDiscountFixedTotal > 0 ? ['Diskon Alat', (int) $itemDiscountFixedTotal] : null,
                    $itemDiscountPercentTotal > 0 ? ['Diskon (%) Instalasi', (int) $itemDiscountPercentTotal] : null,
                ]),
            );
        @endphp
        {{-- Mode pricelist murni menyembunyikan ringkasan; mode pricelist_total memakai
             layout pricelist tapi tetap mencetak ringkasan ini di paling bawah. --}}
        @if ($showTotalSummary ?? !($pricelistMode ?? false))
        <table style="width:100%; border-collapse:collapse; border:0; margin-top:6px;">
            <tr>
                <td style="border:0; padding:0; width:45%;"></td>
                <td style="border:0; padding:0; width:55%;">
                    <table style="width:100%; border-collapse:collapse;">
                        <tr>
                            <td style="text-align:right; width:58%;"><strong>
                                    {{ $labelBaris1 }}
                                </strong></td>
                            <td class="right" style="white-space:nowrap">
                                <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                    <tr style="border:none">
                                        <td align="left" style="border:none"><strong>Rp</strong></td>
                                        <td align="right" style="border:none">
                                            <strong>{{ number_format($hargaBaris1, 0, ',', '.') }}</strong>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>

                        @foreach ($itemDiscountRows as [$labelDiskonItem, $nilaiDiskonItem])
                            <tr>
                                <td style="text-align:right">
                                    <strong>{{ $labelDiskonItem }}</strong>
                                </td>
                                <td class="right" style="white-space:nowrap">
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none"><strong>Rp</strong></td>
                                            <td align="right" style="border:none">
                                                <strong>{{ number_format($nilaiDiskonItem, 0, ',', '.') }}</strong>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endforeach

                        @if ($hasGlobalDiscount)
                            <tr>
                                <td style="text-align:right">
                                    <strong>{{ $labelDiskonGlobal }} ({{ $discountLabel }})</strong>
                                </td>
                                <td class="right" style="white-space:nowrap">
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none"><strong>Rp</strong></td>
                                            <td align="right" style="border:none">
                                                <strong>{{ number_format((int) $discountAmount, 0, ',', '.') }}</strong>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endif

                        @if ($hasAnyDiscount)
                            <tr>
                                <td style="text-align:right"><strong>{{ $labelSetelahDiskon }}</strong></td>
                                <td class="right" style="white-space:nowrap">
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none"><strong>Rp</strong></td>
                                            <td align="right" style="border:none">
                                                <strong>{{ number_format((int) $hargaSebelumPajak, 0, ',', '.') }}</strong>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endif

                        @if ($penawaran->tax_enabled && $taxAmount > 0)
                            <tr>
                                <td style="text-align:right">
                                    <strong>Pajak</strong>
                                </td>
                                <td class="right" style="white-space:nowrap">
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none"><strong>Rp</strong></td>
                                            <td align="right" style="border:none">
                                                <strong>{{ number_format((int) $taxAmount, 0, ',', '.') }}</strong>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endif
                        @if ($penawaran->tax_enabled)
                            <tr>
                                <td style="text-align:right"><strong>Total Harga</strong></td>
                                <td class="right" style="white-space:nowrap">
                                    <table class="price-inline" width="100%" cellpadding="0" cellspacing="0" style="border:none">
                                        <tr style="border:none">
                                            <td align="left" style="border:none"><strong>Rp</strong></td>
                                            <td align="right" style="border:none">
                                                <strong>{{ number_format((int) $grandTotal, 0, ',', '.') }}</strong>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endif
                    </table>
                </td>
            </tr>
        </table>
        {{-- Terbilang dari angka terakhir di kotak ringkasan: Total Harga bila pajak
             aktif, selain itu harga setelah diskon (atau harga bila tanpa diskon). --}}
        @if ($showTerbilang ?? true)
            @php
                $angkaTerbilang = $penawaran->tax_enabled
                    ? (int) $grandTotal
                    : ($hasAnyDiscount ? (int) $hargaSebelumPajak : (int) $hargaBaris1);
            @endphp
            <div style="margin-top:4px; text-align:right; font-style:italic;">
                <strong>Terbilang:</strong> {{ \App\Support\Terbilang::rupiah($angkaTerbilang) }}
            </div>
        @endif
        @endif

        @if ($hasTerms || $signatureRows->count())
            <table style="width:100%; border-collapse:collapse; border:0; margin-top:14px;">
                <tr>
                    <td
                        style="width:{{ $hasWideSignature ? '64%' : '70%' }}; vertical-align:top; border:0; padding:0;">
                        <div style="margin:0; padding:0;">Keterangan :</div>

                        <div style="margin-top:4px; font-size:8pt; line-height:1.1;">
                            @if ($hasTerms)
                                @php
                                    $terms = $penawaran->terms;

                                    $termsByParent = $terms->groupBy('parent_id');

                                    $renderTerms = function ($parentId, $level = 0) use (
                                        &$renderTerms,
                                        $termsByParent,
                                    ) {
                                        $items = $termsByParent[$parentId] ?? collect();

                                        foreach ($items->sort(function ($a, $b) {
                                            return [(int) $a->urutan, (int) $a->id]
                                                <=> [(int) $b->urutan, (int) $b->id];
                                        }) as $term) {
                                            echo '<div style="margin-left:' . $level * 8 . 'px;">';

                                            if ($level == 0) {
                                                echo '- ' . e($term->isi);
                                            } else {
                                                echo '> ' . e($term->isi);
                                            }

                                            echo '</div>';

                                            $renderTerms($term->id, $level + 1);
                                        }
                                    };
                                @endphp

                                {!! $renderTerms(null, 0) !!}
                            @elseif (!empty($valid?->keterangan))
                                <div>- {{ $valid->keterangan }}</div>
                            @else
                                <div>-</div>
                            @endif
                        </div>
                    </td>

                    <td
                        style="width:{{ $hasWideSignature ? '36%' : '30%' }}; vertical-align:top; border:0; padding:0; text-align:center;">
                        <div style="margin:0; padding:0; text-align:center;">
                            @foreach ($signatureRows as $sg)
                                <div style="font-size:9pt;margin:0; padding:0;">Hormat kami,</div>
                                <div style="font-size:9pt; margin:2px 0 0 0;">
                                    {{ $sg->kota }},
                                    {{ $penawaran->tanggal_penawaran
                                        ? $penawaran->tanggal_penawaran->locale('id')->isoFormat('D MMMM YYYY')
                                        : $penawaran->created_at->locale('id')->isoFormat('D MMMM YYYY') }}
                                </div>

                                <div style="text-align:center; margin-top:4px;">
                                    @php
                                        $signatureName = trim((string) ($sg->nama ?? ''));
                                        $isWideSignature =
                                            strcasecmp($signatureName, 'Dewi Setiawati') === 0;
                                        $isRaisedSignature = str_contains(strtolower($signatureName), 'akhmad zaeni');
                                        $signatureWrapWidth = $isWideSignature ? '255px' : '220px';
                                        $signatureImageWidth = $isWideSignature ? '270px' : '100px';
                                        $signatureImageBottom = $isRaisedSignature ? '14px' : '0';
                                    @endphp
                                    <div
                                        style="position:relative; width:{{ $signatureWrapWidth }}; height:100px; margin:0 auto;">

                                        @php
                                            $ttdSrc = null;
                                            // Ttd pembuat penawaran hanya jadi cadangan kalau penanda tangannya
                                            // memang pembuat itu sendiri. Kalau ttd baris ini sudah dihapus untuk
                                            // orang lain, jangan tampilkan ttd pembuat di bawah nama orang itu.
                                            $creatorName = trim((string) ($penawaran->user?->name ?? ''));
                                            $signedByCreator =
                                                $signatureName !== '' &&
                                                strcasecmp($signatureName, $creatorName) === 0;
                                            foreach (
                                                array_filter([
                                                    $sg->ttd_path ?? null,
                                                    $signedByCreator ? $penawaran->user?->ttd ?? null : null,
                                                ])
                                                as $candidateTtd
                                            ) {
                                                $ttdSrc = $pdfImageDataUri($candidateTtd);
                                                if ($ttdSrc) {
                                                    break;
                                                }
                                            }

                                            $stampPath = $kop['stamp'] ?? public_path('images/cap_arsol.png');
                                        @endphp

                                        {{-- TTD --}}
                                        @if ($ttdSrc)
                                            <img src="{{ $ttdSrc }}"
                                                style="
                position:absolute;
                @if ($isWideSignature)
                left:56%;
                top:54%;
                transform:translate(-50%, -50%);
                @else
                left:50%;
                bottom:{{ $signatureImageBottom }};
                transform:translateX(-50%);
                @endif
                width:{{ $signatureImageWidth }};
                height:auto;
                z-index:1;
            ">
                                        @endif

                                        {{-- STEMPEL --}}
                                        @if ($penawaran->approval && $penawaran->approval->status === 'disetujui' && file_exists($stampPath))
                                            <img src="{{ $stampPath }}"
                                                style="
                position:absolute;
                left:50%;
                top:50%;
                transform:translate(-50%, -50%);
                width:220px;
                opacity:0.5;
                z-index:2;
            ">
                                        @endif

                                    </div>


                                    <div style="font-size:10pt; font-weight:700; margin:0;text-decoration:underline">
                                        {{ $sg->nama }}</div>

                                    <div style="font-size:9pt; margin:2px 0 0 0;">
                                        {{ $sg->jabatan }}</div>
                                </div>
                            @endforeach
                        </div>
                    </td>
                </tr>
            </table>
        @endif

    </div>
</body>

</html>
