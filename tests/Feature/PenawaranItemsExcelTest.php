<?php

use App\Models\Company;
use App\Models\DocNumber;
use App\Models\Penawaran;
use App\Models\PenawaranItem;
use App\Models\PenawaranItemDetail;
use App\Models\User;
use App\Services\XlsxWriter;

function penawaranExcelSheetXml(string $xlsx): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'pnw_xlsx_test_');
    file_put_contents($tmp, $xlsx);

    try {
        $zip = new ZipArchive;
        expect($zip->open($tmp))->toBeTrue();
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
    } finally {
        @unlink($tmp);
    }

    expect($xml)->toBeString();

    return $xml;
}

function penawaranExcelFixture(): array
{
    $company = Company::firstOrCreate(['code' => 'XLS-ITEMS'], ['name' => 'Excel Items Company']);
    $user = User::factory()->create(['company_id' => $company->id]);
    $docNumber = DocNumber::create([
        'company_id' => $company->id,
        'prefix' => 'SPH02',
        'seq' => 88,
        'month' => 12,
        'year' => 2026,
        'doc_no' => '088/SPH02/AS/XII/2026',
    ]);
    $penawaran = Penawaran::create([
        'company_id' => $company->id,
        'id_user' => $user->id,
        'doc_number_id' => $docNumber->id,
        'judul' => 'Penawaran Excel Item',
        'instansi_tujuan' => 'Dinas Test',
        'tanggal_penawaran' => '2026-12-02',
        'tax_enabled' => true,
        'tax_rate' => 11,
        'date_created' => now()->timestamp,
        'date_updated' => now()->timestamp,
    ]);

    $item = PenawaranItem::create([
        'penawaran_id' => $penawaran->id,
        'urutan' => 1,
        'judul' => 'Paket Sensor Radar',
        'catatan' => 'Termasuk instalasi di lokasi',
        'qty' => 3,
        'satuan' => 'Set',
        'markup' => 1.2,
        'discount_enabled' => true,
        'discount_type' => 'percent',
        'discount_value' => 10,
    ]);
    PenawaranItemDetail::create([
        'penawaran_item_id' => $item->id,
        'urutan' => 1,
        'nama' => 'Sensor Radar',
        'spesifikasi' => 'IP68',
        'qty' => 1,
        'satuan' => 'unit',
        'harga' => 5000000,
    ]);
    PenawaranItemDetail::create([
        'penawaran_item_id' => $item->id,
        'urutan' => 2,
        'nama' => 'Logger',
        'qty' => 1,
        'satuan' => 'unit',
        'harga' => 2000000,
    ]);

    return [$user, $penawaran->fresh('docNumber')];
}

test('penawaran item list can be downloaded as xlsx', function () {
    [$user, $penawaran] = penawaranExcelFixture();

    $response = $this->actingAs($user)->get(route('penawaran.excel', $penawaran->pdfRouteKey()));

    $response->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('Penawaran Excel Item.xlsx');

    $xlsx = $response->streamedContent();
    expect($xlsx)->toStartWith('PK');

    $sheet = penawaranExcelSheetXml($xlsx);
    expect($sheet)
        ->toContain('No. Dokumen : 088/SPH02/AS/XII/2026')
        ->toContain('Dinas Test')
        ->toContain('Paket Sensor Radar')
        ->toContain('Termasuk instalasi di lokasi')
        ->toContain('a. Sensor Radar - IP68')
        ->toContain('b. Logger')
        ->toContain('Diskon (Rp)')
        // 7.000.000 x markup 1,2 = 8.400.000 satuan; x3 = 25.200.000; diskon 10% = 2.520.000.
        ->toContain('<v>8400000</v>')
        ->toContain('<v>2520000</v>')
        ->toContain('<v>22680000</v>')
        ->toContain('Harga Sebelum Diskon')
        ->toContain('<v>25200000</v>')
        ->toContain('Pajak (11%)')
        ->toContain('<v>2494800</v>')
        ->toContain('Total Harga')
        ->toContain('<v>25174800</v>');
});

function penawaranExcelRowXml(string $sheetXml, string $needle): string
{
    preg_match_all('#<row [^>]*>.*?</row>#s', $sheetXml, $rows);

    foreach ($rows[0] as $row) {
        if (str_contains($row, $needle)) {
            return $row;
        }
    }

    return '';
}

test('penawaran item xlsx lists each rincian with qty, unit, price and subtotal', function () {
    [$user, $penawaran] = penawaranExcelFixture();

    $xlsx = $this->actingAs($user)
        ->get(route('penawaran.excel', $penawaran->pdfRouteKey()))
        ->streamedContent();
    $sheet = penawaranExcelSheetXml($xlsx);

    // Harga rincian sudah termasuk markup item 1,2 (5.000.000 -> 6.000.000, 2.000.000 -> 2.400.000),
    // sama dengan PDF Pricelist + Total, jadi jumlahnya 8.400.000 = harga satuan item.
    $sensor = penawaranExcelRowXml($sheet, 'a. Sensor Radar - IP68');
    expect($sensor)
        ->toContain('<v>1</v>')
        ->toContain('>unit</t>')
        ->toContain('<v>6000000</v>');
    expect(substr_count($sensor, '<v>6000000</v>'))->toBe(2);

    $logger = penawaranExcelRowXml($sheet, 'b. Logger');
    expect(substr_count($logger, '<v>2400000</v>'))->toBe(2);
});

test('penawaran item xlsx never exposes the raw base price of a detail', function () {
    [$user, $penawaran] = penawaranExcelFixture();

    $xlsx = $this->actingAs($user)
        ->get(route('penawaran.excel', $penawaran->pdfRouteKey()))
        ->streamedContent();

    expect(penawaranExcelSheetXml($xlsx))
        ->not->toContain('<v>5000000</v>')
        ->not->toContain('<v>2000000</v>')
        ->not->toContain('<v>7000000</v>');
});

test('penawaran item xlsx leaves a rincian without price empty', function () {
    [$user, $penawaran] = penawaranExcelFixture();
    PenawaranItemDetail::create([
        'penawaran_item_id' => $penawaran->items()->first()->id,
        'urutan' => 3,
        'nama' => 'Garansi satu tahun',
        'qty' => 1,
        'satuan' => 'paket',
        'harga' => 0,
    ]);

    $xlsx = $this->actingAs($user)
        ->get(route('penawaran.excel', $penawaran->pdfRouteKey()))
        ->streamedContent();

    $row = penawaranExcelRowXml(penawaranExcelSheetXml($xlsx), 'c. Garansi satu tahun');
    expect($row)->not->toBe('')->not->toContain('<v>')->not->toContain('>paket</t>');
});

test('penawaran item xlsx drops the discount column when nothing is discounted', function () {
    [$user, $penawaran] = penawaranExcelFixture();
    $penawaran->items()->update(['discount_enabled' => false]);

    $xlsx = $this->actingAs($user)
        ->get(route('penawaran.excel', $penawaran->pdfRouteKey()))
        ->streamedContent();

    expect(penawaranExcelSheetXml($xlsx))
        ->not->toContain('Diskon')
        ->toContain('<v>25200000</v>')
        ->toContain('<v>2772000</v>')
        ->toContain('<v>27972000</v>');
});

test('penawaran item xlsx follows the same view access as the pdf', function () {
    [, $penawaran] = penawaranExcelFixture();

    $otherCompany = Company::firstOrCreate(['code' => 'XLS-OTHER'], ['name' => 'Other Company']);
    $outsider = User::factory()->create(['company_id' => $otherCompany->id]);

    $this->actingAs($outsider)
        ->get(route('penawaran.excel', $penawaran->pdfRouteKey()))
        ->assertForbidden();

    auth()->logout();

    $this->get(route('penawaran.excel', $penawaran->pdfRouteKey()))
        ->assertRedirect();
});

test('penawaran show page links to the item excel download', function () {
    [$user, $penawaran] = penawaranExcelFixture();

    $this->actingAs($user)
        ->get(route('penawaran.show', $penawaran))
        ->assertOk()
        ->assertSee(route('penawaran.excel', $penawaran->pdfRouteKey()), false)
        ->assertSee('Download Excel');
});

test('xlsx writer escapes text, strips control characters and keeps numbers numeric', function () {
    $sheet = new XlsxWriter('Uji / Sheet: panjang sekali sampai lebih dari tiga puluh satu karakter');
    $sheet->addRow([
        ['v' => "=1+1 <b>&\x01x", 's' => ['bold' => true]],
        ['v' => 12500, 's' => ['fmt' => 'money']],
        ['v' => 2.5],
        ['v' => 'gabung', 'span' => 2],
    ]);

    $xlsx = $sheet->toString();
    $xml = penawaranExcelSheetXml($xlsx);

    expect($xml)
        ->toContain('t="inlineStr"')
        ->toContain('=1+1 &lt;b&gt;&amp;x')
        ->not->toContain("\x01")
        ->toContain('<v>12500</v>')
        ->toContain('<v>2.5</v>')
        ->toContain('<mergeCell ref="D1:E1"/>');

    $tmp = tempnam(sys_get_temp_dir(), 'pnw_xlsx_test_');
    file_put_contents($tmp, $xlsx);
    $zip = new ZipArchive;
    $zip->open($tmp);
    $workbook = $zip->getFromName('xl/workbook.xml');
    $zip->close();
    @unlink($tmp);

    preg_match('/<sheet name="([^"]*)"/', $workbook, $m);
    expect(mb_strlen($m[1]))->toBeLessThanOrEqual(31)->and($m[1])->not->toContain('/')->not->toContain(':');
});
