<?php

use App\Models\Company;
use App\Models\DocNumber;
use App\Models\Invoice;
use App\Models\Penawaran;
use App\Models\PenawaranItem;
use App\Models\PenawaranItemDetail;
use App\Models\User;
use Illuminate\Support\Facades\View;

/** Penawaran 1 item Rp 500.000 untuk merender documents.penawaran_full. */
function penawaranTerbilangSiapkan(array $atribut = []): array
{
    config(['app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);

    $company = Company::firstOrCreate(['code' => 'PDF-TBL'], ['name' => 'PDF Terbilang Company']);
    $user = User::factory()->create(['company_id' => $company->id]);
    $docNumber = DocNumber::create([
        'company_id' => $company->id,
        'prefix' => 'SPH02',
        'seq' => 301,
        'month' => 12,
        'year' => 2026,
        'doc_no' => '301/SPH02/AS/XII/2026-' . uniqid(),
    ]);
    $penawaran = Penawaran::create(array_merge([
        'company_id' => $company->id,
        'id_user' => $user->id,
        'doc_number_id' => $docNumber->id,
        'judul' => 'Penawaran Terbilang',
        'instansi_tujuan' => 'Instansi Test',
        'nama_pekerjaan' => 'Pekerjaan Test',
        'lokasi_pekerjaan' => 'Yogyakarta',
        'tanggal_penawaran' => '2026-12-04',
        'tax_enabled' => true,
        'tax_rate' => 11,
        'date_created' => now()->timestamp,
        'date_updated' => now()->timestamp,
    ], $atribut));
    $item = PenawaranItem::create([
        'penawaran_id' => $penawaran->id,
        'urutan' => 1,
        'judul' => 'Automatic Weather Station',
        'qty' => 1,
        'satuan' => 'paket',
        'subtotal' => 500000,
    ]);
    PenawaranItemDetail::create([
        'penawaran_item_id' => $item->id,
        'urutan' => 1,
        'nama' => 'Sensor Curah Hujan',
        'qty' => 1,
        'harga' => 500000,
        'subtotal' => 500000,
    ]);

    $penawaran->load(['docNumber', 'cover', 'company', 'validity', 'terms', 'user.roles', 'signatures', 'items.details']);

    return [
        'penawaran' => $penawaran,
        'docNo' => $docNumber->doc_no,
        'total' => 500000,
        'kop' => [
            'logo' => public_path('images/logo_arsol.png'),
            'stamp' => public_path('images/cap_arsol.png'),
            'nama' => $company->name,
            'alamat' => 'Alamat Test',
            'telp' => '000',
            'email' => 'test@example.com',
        ],
    ];
}

test('penawaran pdf spells the total harga in words under the summary', function () {
    $data = penawaranTerbilangSiapkan();

    // 500.000 + PPN 11% = 555.000
    $full = view('documents.penawaran_full', $data)->render();
    $pricelistTotal = view('documents.penawaran_full', $data + ['pricelistMode' => true, 'showTotalSummary' => true])->render();
    $pricelist = view('documents.penawaran_full', $data + ['pricelistMode' => true, 'showTotalSummary' => false])->render();

    expect($full)->toContain('555.000')
        ->and($full)->toContain('<strong>Terbilang:</strong> Lima Ratus Lima Puluh Lima Ribu Rupiah')
        ->and($pricelistTotal)->toContain('Terbilang:')
        // Mode pricelist murni tidak punya ringkasan total, jadi tanpa terbilang
        ->and($pricelist)->not()->toContain('Terbilang:');
});

test('penawaran pdf without tax spells the price after discount', function () {
    $data = penawaranTerbilangSiapkan([
        'tax_enabled' => false,
        'discount_enabled' => true,
        'discount_type' => 'percent',
        'discount_value' => 10,
    ]);

    // 500.000 - 10% = 450.000, belum termasuk PPN
    $html = view('documents.penawaran_full', $data)->render();

    expect($html)->toContain('450.000')
        ->and($html)->toContain('<strong>Terbilang:</strong> Empat Ratus Lima Puluh Ribu Rupiah');
});

test('terbilang can be left out of the pdf for every mode', function () {
    $data = penawaranTerbilangSiapkan();

    foreach ([[], ['pricelistMode' => true, 'showTotalSummary' => true]] as $mode) {
        $tanpa = view('documents.penawaran_full', $data + $mode + ['showTerbilang' => false])->render();
        $dengan = view('documents.penawaran_full', $data + $mode + ['showTerbilang' => true])->render();

        // Ringkasan total tetap tercetak; hanya baris terbilang yang hilang
        expect($tanpa)->not()->toContain('Terbilang:')
            ->and($tanpa)->toContain('555.000')
            ->and($dengan)->toContain('Terbilang:');
    }
});

test('penawaran pdf route shows terbilang unless terbilang=0 is requested', function () {
    $data = penawaranTerbilangSiapkan();
    $penawaran = $data['penawaran'];
    $user = User::find($penawaran->id_user);
    $dilihat = [];

    View::composer('documents.penawaran_full', function ($view) use (&$dilihat) {
        $dilihat[] = $view->getData()['showTerbilang'] ?? null;
    });

    $kunci = $penawaran->pdfRouteKey();
    foreach ([
        [route('penawaran.pdf', $kunci), true],
        [route('penawaran.pdf', ['penawaran' => $kunci, 'terbilang' => 1]), true],
        [route('penawaran.pdf', ['penawaran' => $kunci, 'terbilang' => 0]), false],
        [route('penawaran.pdf', ['penawaran' => $kunci, 'mode' => 'pricelist_total', 'terbilang' => 0]), false],
        [route('penawaran.pdf', ['penawaran' => $kunci, 'mode' => 'pricelist_total']), true],
    ] as [$url, $harapan]) {
        $dilihat = [];
        $this->actingAs($user)->get($url)->assertOk();
        expect($dilihat)->toBe([$harapan]);
    }
});

test('penawaran page offers the terbilang switch in the download menu', function () {
    $data = penawaranTerbilangSiapkan();
    $penawaran = $data['penawaran'];
    $user = User::find($penawaran->id_user);

    $this->actingAs($user)->get(route('penawaran.show', $penawaran))
        ->assertOk()
        ->assertSee('id="pdf-terbilang-toggle"', false)
        ->assertSee('Tampilkan Terbilang')
        // setiap mode PDF ikut disesuaikan oleh pilihan itu
        ->assertSee('data-penawaran-pdf-link', false);
});

test('invoice terbilang keeps its wording through the shared helper', function () {
    expect(Invoice::terbilang(1_500_000))->toBe('Satu Juta Lima Ratus Ribu')
        ->and((new Invoice(['grand_total' => 2_775_000.75]))->terbilang)
        ->toBe('Dua Juta Tujuh Ratus Tujuh Puluh Lima Ribu Rupiah');
});
