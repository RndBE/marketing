<?php

use App\Mcp\Servers\PenawaranServer;
use App\Mcp\Tools\BuatPenawaran;
use App\Models\AsistenPercakapan;
use App\Models\Penawaran;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

// Router LLM dipalsukan di tingkat HTTP: respons SSE /chat/completions seperti aslinya,
// teks dan argumen tool dikirim dicicil per chunk. Tool CRM-nya asli.
function routerSse(string $teks = '', array $panggilan = [], string $nalar = ''): string
{
    $chunk = fn (array $delta, ?string $selesai = null) => 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $selesai]]])."\n\n";
    $sse = $nalar !== '' ? $chunk(['reasoning_content' => $nalar]) : '';

    if ($teks !== '') {
        $tengah = intdiv(mb_strlen($teks), 2);
        $sse .= $chunk(['content' => mb_substr($teks, 0, $tengah)]).$chunk(['content' => mb_substr($teks, $tengah)]);
    }

    foreach ($panggilan as $i => [$nama, $argumen]) {
        $json = json_encode($argumen ?: new stdClass);
        $tengah = intdiv(strlen($json), 2);
        $sse .= $chunk(['tool_calls' => [['index' => $i, 'id' => "call_{$nama}_{$i}", 'type' => 'function', 'function' => ['name' => $nama, 'arguments' => substr($json, 0, $tengah)]]]]);
        $sse .= $chunk(['tool_calls' => [['index' => $i, 'function' => ['arguments' => substr($json, $tengah)]]]]);
    }

    return $sse.$chunk([], $panggilan ? 'tool_calls' : 'stop')."data: [DONE]\n\n";
}

/** @param string|array{0: string, 1: int} ...$respons badan SSE, atau [badan, status HTTP] */
function routerPalsu(string|array ...$respons): void
{
    $urutan = Http::sequence();

    foreach ($respons as $r) {
        [$badan, $status] = is_array($r) ? $r : [$r, 200];
        $urutan->push($badan, $status, ['Content-Type' => $status === 200 ? 'text/event-stream' : 'application/json']);
    }

    Http::fake(['router.uji/*' => $urutan]);
}

/** @return list<array> payload yang dikirim ke router, berurutan */
function routerKiriman(): array
{
    return Http::recorded()->map(fn ($r) => $r[0]->data())->values()->all();
}

function asistenIzinkan(User $user): User
{
    $user->roles()->first()->permissions()->attach(Permission::where('slug', 'use-asisten-ai')->value('id'));

    return $user;
}

beforeEach(function () {
    config(['services.copilot' => [
        'url' => 'https://router.uji/v1', 'kunci' => 'kunci-uji', 'model' => 'CRM-Marketing', 'maks_token' => 8192, 'reasoning' => 'high',
    ]]);
    Http::preventStrayRequests();
    Sleep::fake();
});

test('sales: asisten mencari harga, menunggu konfirmasi, lalu membuat penawaran tepat satu kali', function () {
    [, $user, $bundle] = mcpSiapkanKatalog();
    asistenIzinkan($user);

    routerPalsu(
        routerSse('', [['cari-bundle', ['q' => 'AWLR']]], 'Perlu cek harga katalog.'),
        routerSse("Draft:\n\n| Item | Qty |\n|---|---|\n| AWLR | 3 |", [['buat-penawaran', [
            'judul' => 'Pengadaan AWLR',
            'items' => [['bundle_id' => $bundle->id, 'qty' => 3]],
        ]]]),
        routerSse('Penawaran sudah dibuat.'),
    );

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), [
        'pesan' => 'Buatkan penawaran 3 unit AWLR',
        'halaman' => ['judul' => 'Daftar Penawaran', 'path' => '/penawaran'],
    ])->assertOk()
        ->assertJsonPath('status', 'lanjut')
        ->assertJsonCount(1, 'item')
        ->assertJsonPath('item.0.teks', 'Buatkan penawaran 3 unit AWLR')
        ->json('id');

    $this->postJson(route('asisten.langkah', $id))->assertOk()
        ->assertJsonPath('status', 'lanjut')
        ->assertJsonPath('item.1.jenis', 'ai')
        ->assertJsonPath('item.1.langkah.0', ['jenis' => 'langkah', 'id' => 'call_cari-bundle_0', 'label' => 'Mencari bundle price list', 'detail' => 'AWLR', 'status' => 'jalan']);

    $this->postJson(route('asisten.langkah', $id))->assertOk()
        ->assertJsonPath('status', 'konfirmasi')
        ->assertJsonPath('item.1.langkah.0.status', 'ok')
        ->assertJsonPath('item.1.blok.0.jenis', 'teks')
        ->assertJsonPath('item.1.blok.1.jenis', 'konfirmasi')
        ->assertJsonPath('item.1.blok.1.draft.items.0.qty', 3);

    // Langkah tidak pernah menjalankan buat-penawaran; hanya tombol konfirmasi.
    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'konfirmasi');
    expect(Penawaran::count())->toBe(0);

    $this->postJson(route('asisten.setujui', $id))->assertOk()
        ->assertJsonPath('status', 'lanjut')
        ->assertJsonPath('item.1.blok.1.jenis', 'penawaran')
        ->assertJsonPath('item.1.blok.1.no_dokumen', fn ($no) => str_starts_with($no, '001/SPH'))
        ->assertJsonPath('item.1.blok.1.total', 144_000_000); // 3 x 48jt (harga Sekarang bundle)

    // Klik ganda tidak membuat penawaran kedua.
    $this->postJson(route('asisten.setujui', $id))->assertOk();
    expect(Penawaran::count())->toBe(1)
        ->and(Penawaran::sole()->id_user)->toBe($user->id);

    $this->postJson(route('asisten.langkah', $id))->assertOk()
        ->assertJsonPath('status', 'selesai')
        ->assertJsonPath('item.1.blok.2.html', "<p>Penawaran sudah dibuat.</p>\n");

    [$p1, $p2] = routerKiriman();
    expect($p1)->toMatchArray(['model' => 'CRM-Marketing', 'stream' => true, 'max_completion_tokens' => 8192])
        ->and(collect($p1['tools'])->pluck('function.name')->all())->toContain('cari-bundle', 'buat-penawaran', 'buka-halaman')
        ->and($p1['messages'][0]['role'])->toBe('system')
        ->and($p1['messages'][1]['content'])->toBe("<halaman judul=\"Daftar Penawaran\" path=\"/penawaran\" />\n\nBuatkan penawaran 3 unit AWLR");

    // Putaran kedua: reasoning_content giliran ini dikirim balik, hasil tool ikut, kolom bantu panel tidak.
    [, , $asisten, $tool] = $p2['messages'];
    expect($asisten['reasoning_content'])->toBe('Perlu cek harga katalog.')
        ->and($asisten['tool_calls'][0]['function'])->toBe(['name' => 'cari-bundle', 'arguments' => '{"q":"AWLR"}'])
        ->and($tool)->toHaveKeys(['role', 'tool_call_id', 'content'])->not->toHaveKey('gagal')
        ->and($tool['tool_call_id'])->toBe('call_cari-bundle_0')
        ->and($tool['content'])->toContain('Beacon Data logger AWLR');
});

test('model strict: parameter opsional boleh null dan nilai pengisi dibuang sebelum tool jalan', function () {
    [, $user, $bundle] = mcpSiapkanKatalog();
    asistenIzinkan($user);

    // Bentuk yang benar-benar dikirim combo GPT-5 saat uji langsung: semua kolom terisi.
    routerPalsu(routerSse('Draft siap.', [['buat-penawaran', [
        'judul' => 'Pengadaan AWLR', 'id_pic' => 0, 'instansi_tujuan' => 'BBWS Uji', 'nama_pekerjaan' => '', 'catatan' => null,
        'perusahaan' => '', 'diskon' => null, 'pajak_persen' => 11,
        'items' => [['bundle_id' => $bundle->id, 'judul' => '', 'qty' => 2, 'satuan' => 'Paket', 'markup' => 1, 'diskon' => null, 'rincian' => null]],
    ]]]));

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'Penawaran 2 AWLR'])->json('id');
    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'konfirmasi')
        ->assertJsonPath('item.1.blok.1.draft.items.0.ganti_rincian', null);
    $this->postJson(route('asisten.setujui', $id))->assertJsonPath('item.1.blok.1.jenis', 'penawaran');

    $penawaran = Penawaran::with('items.details')->sole();
    expect($penawaran->id_pic)->toBeNull()
        ->and($penawaran->items->sole()->details->pluck('nama')->all())->toBe(['Datalogger BL-110', 'Sensor Radar'])
        ->and($penawaran->calcItemsSubtotal())->toBe(96_000_000); // 2 x 48jt (harga Sekarang)

    $skema = collect(routerKiriman()[0]['tools'])->firstWhere('function.name', 'buat-penawaran')['function']['parameters'];
    expect($skema['properties']['judul']['type'])->toBe('string')
        ->and($skema['properties']['id_pic']['type'])->toBe(['integer', 'null'])
        ->and($skema['properties']['items']['items']['properties']['rincian']['type'])->toBe(['array', 'null']);
});

test('langkah lewat SSE mengalirkan tahap, centang tool, dan HTML jawaban sebelum hasil akhir', function () {
    [, $user] = mcpSiapkanKatalog();
    asistenIzinkan($user);
    routerPalsu(routerSse('', [['cari-bundle', ['q' => 'AWLR']]]), routerSse('**Harga** AWLR ada di katalog.'));

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'Harga AWLR?'])->json('id');
    $langkah = fn () => collect(explode("\n\n", $this->post(route('asisten.langkah', $id), [], ['Accept' => 'text/event-stream'])
        ->assertOk()->assertHeader('X-Accel-Buffering', 'no')->streamedContent()))
        ->map(fn ($blok) => trim(Str::after($blok, 'data:')))->filter()->values();

    // Langkah 1: model memahami pertanyaan lalu memilih tool.
    $e1 = $langkah();
    expect($e1->last())->toBe('[DONE]')
        ->and($e1->slice(0, -1)->map(fn ($d) => json_decode($d, true))->values()->all())
        ->sequence(['tahap' => 'paham'], ['tahap' => 'pilih'], fn ($e) => $e->selesai->status->toBe('lanjut'));

    // Langkah 2: tool dicentang, model menimbang, jawaban mengalir sebagai HTML, lalu hasil akhir.
    $e2 = $langkah()->reject('[DONE]')->map(fn ($d) => json_decode($d, true))->values();
    expect($e2->take(4)->all())->toBe([['tahap' => 'data'], ['alat' => 'call_cari-bundle_0', 'status' => 'ok'], ['tahap' => 'timbang'], ['tahap' => 'tulis']])
        ->and($e2[4]['html'])->toContain('<strong>Harga</strong>')
        ->and($e2->last()['selesai']['status'])->toBe('selesai')
        ->and($e2->last()['selesai']['item'][1]['durasi'])->toBeInt()
        ->and($e2->last()['selesai']['item'][1]['blok'][0]['html'])->toBe("<p><strong>Harga</strong> AWLR ada di katalog.</p>\n");
});

test('direksi: ringkasan-crm berjalan tanpa argumen dan menghitung penawaran semua sales', function () {
    [$company, $sales, $bundle] = mcpSiapkanKatalog();
    PenawaranServer::actingAs($sales)->tool(BuatPenawaran::class, [
        'judul' => 'AWLR',
        'items' => [['bundle_id' => $bundle->id, 'qty' => 2]],
    ])->assertOk();

    $direksi = mcpSales($company, ['view-all-penawaran', 'use-asisten-ai']);

    routerPalsu(routerSse('', [['ringkasan-crm', []]]), routerSse('Bulan ini ada 1 penawaran.'));

    $id = $this->actingAs($direksi)->postJson(route('asisten.pesan'), ['pesan' => 'Ringkasan bulan ini'])->json('id');
    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'lanjut');
    $this->postJson(route('asisten.langkah', $id))
        ->assertJsonPath('status', 'selesai')
        ->assertJsonPath('item.1.langkah.0.status', 'ok')
        ->assertJsonPath('item.1.blok.0.html', "<p>Bulan ini ada 1 penawaran.</p>\n");

    // Direksi tanpa izin susun penawaran tidak ditawari tool penyusun.
    expect(collect(routerKiriman()[0]['tools'])->pluck('function.name')->all())
        ->toBe(['daftar-penawaran', 'ringkasan-crm', 'buka-halaman']);

    $hasil = json_decode(AsistenPercakapan::find($id)->pesan[2]['content'], true);
    expect($hasil['penawaran']['jumlah'])->toBe(1)
        ->and($hasil['penawaran']['nilai'])->toBe(96_000_000)
        ->and($hasil['per_sales'][0]['sales'])->toBe($sales->name);
});

test('pesan baru (revisi) menutup kartu konfirmasi tanpa membuat penawaran', function () {
    [, $user, $bundle] = mcpSiapkanKatalog();
    asistenIzinkan($user);

    $draft = routerSse('', [['buat-penawaran', ['judul' => 'AWLR', 'items' => [['bundle_id' => $bundle->id]]]]], 'Nalar giliran lama.');
    routerPalsu($draft, $draft);

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'Penawaran AWLR'])->json('id');
    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'konfirmasi');

    $this->postJson(route('asisten.pesan'), ['percakapan_id' => $id, 'pesan' => 'Ganti jadi 5 unit'])
        ->assertJsonPath('status', 'lanjut')
        ->assertJsonPath('item.1.langkah.0', ['jenis' => 'langkah', 'id' => 'call_buat-penawaran_0', 'label' => 'Penawaran belum dibuat', 'detail' => 'AWLR', 'status' => 'batal'])
        ->assertJsonPath('item.2.teks', 'Ganti jadi 5 unit');

    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'konfirmasi');
    expect(Penawaran::count())->toBe(0);

    // Panggilan yang ditutup dijawab dulu (urutan wajib API), dan nalar giliran lama tidak dikirim lagi.
    $pesan = routerKiriman()[1]['messages'];
    expect(array_column($pesan, 'role'))->toBe(['system', 'user', 'assistant', 'tool', 'user'])
        ->and($pesan[2])->not->toHaveKey('reasoning_content')
        ->and($pesan[3]['tool_call_id'])->toBe('call_buat-penawaran_0')
        ->and($pesan[4]['content'])->toBe('Ganti jadi 5 unit');
});

test('router menolak field token lalu menulis tool sebagai teks: payload dibetulkan dan jawaban dipaksa', function () {
    [, $user] = mcpSiapkanKatalog();
    asistenIzinkan($user);

    routerPalsu(
        [json_encode(['error' => ['message' => "Unsupported parameter: 'max_completion_tokens'. Use 'max_tokens' instead."]]), 400],
        routerSse('<｜DSML｜function_calls><｜DSML｜invoke name="cari-bundle">'),
        routerSse('Halo, ada yang bisa dibantu?'),
    );

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'halo'])->json('id');
    $this->postJson(route('asisten.langkah', $id))->assertOk()
        ->assertJsonPath('status', 'selesai')
        ->assertJsonPath('item.1.blok.0.html', "<p>Halo, ada yang bisa dibantu?</p>\n");

    [$ditolak, $dibetulkan, $dipaksa] = routerKiriman();
    expect($ditolak)->toHaveKey('max_completion_tokens')
        ->and($dibetulkan)->toHaveKey('max_tokens')->not->toHaveKey('max_completion_tokens')
        ->and($dipaksa['tool_choice'])->toBe('none')
        ->and(end($dipaksa['messages'])['role'])->toBe('system');
});

test('router gagal terus: dicoba 3 kali, panel menerima galat, riwayat tidak berubah', function () {
    [, $user] = mcpSiapkanKatalog();
    asistenIzinkan($user);

    $gagal = [json_encode(['error' => ['message' => 'upstream timeout']]), 503];
    routerPalsu($gagal, $gagal, $gagal);

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'halo'])->json('id');
    $this->postJson(route('asisten.langkah', $id))
        ->assertStatus(502)
        ->assertJsonPath('pesan', 'Layanan AI sedang bermasalah. Coba lagi.');

    Http::assertSentCount(3);
    Sleep::assertSleptTimes(2);
    expect(AsistenPercakapan::find($id)->pesan)->toHaveCount(1);
});

test('asisten butuh izin use-asisten-ai dan percakapan orang lain tidak bisa dibuka', function () {
    [$company, $user] = mcpSiapkanKatalog();
    $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'halo'])->assertForbidden();

    $pemilik = mcpSales($company, ['use-asisten-ai']);
    $percakapan = AsistenPercakapan::create(['user_id' => $pemilik->id, 'judul' => 'x', 'pesan' => []]);

    $lain = mcpSales($company, ['use-asisten-ai']);
    $this->actingAs($lain)->getJson(route('asisten.show', $percakapan))->assertNotFound();
    $this->actingAs($lain)->postJson(route('asisten.langkah', $percakapan))->assertNotFound();
});

test('izin view-all-asisten: pemantau melihat percakapan semua pengguna (hanya baca), lainnya ditolak', function () {
    [$company, $user, $bundle] = mcpSiapkanKatalog();
    asistenIzinkan($user);
    routerPalsu(
        routerSse('Draft siap.', [['buat-penawaran', ['judul' => 'Pengadaan AWLR', 'items' => [['bundle_id' => $bundle->id]]]]]),
        routerSse('Sudah dibuat dan masuk approval.'),
    );

    $id = $this->actingAs($user)->postJson(route('asisten.pesan'), ['pesan' => 'Penawaran AWLR untuk BBWS'])->json('id');
    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'konfirmasi');
    $this->postJson(route('asisten.setujui', $id));
    $this->postJson(route('asisten.langkah', $id))->assertJsonPath('status', 'selesai');
    $no = Penawaran::with('docNumber')->sole()->docNumber->doc_no;

    $pemantau = mcpSales($company, ['view-all-asisten']);
    $this->actingAs($pemantau)->get(route('asisten.pantau.index', ['user_id' => $user->id]))->assertOk()
        ->assertSee(['Penawaran AWLR untuk BBWS', $user->name, $no, 'Selesai']);
    $this->actingAs($pemantau)->get(route('asisten.pantau.show', $id))->assertOk()
        ->assertSee(['Penawaran AWLR untuk BBWS', 'Sudah dibuat dan masuk approval.', $no, 'Penawaran dibuat'])
        ->assertDontSee(route('asisten.setujui', $id));

    // Pemilik percakapan pun tidak bisa membuka halaman pantau tanpa izinnya.
    $this->actingAs($user)->get(route('asisten.pantau.index'))->assertForbidden();
    $this->actingAs($user)->get(route('asisten.pantau.show', $id))->assertForbidden();
});
