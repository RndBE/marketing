<?php

use App\Models\Company;
use App\Models\Penawaran;
use App\Models\Permission;
use App\Models\Pic;
use App\Models\Role;
use App\Models\User;
use App\Models\UsulanPenawaran;
use App\Services\TugasPenawaranHarga;
use Illuminate\Support\Facades\DB;

/**
 * Pengguna dengan izin trade flow lengkap. $peran dipakai sebagai slug peran,
 * supaya aturan "pemegang izin lihat-semua (admin_project) melihat semua" dan "admin = cadangan" bisa diuji.
 */
function penerimaUser(Company $company, string $label, ?string $peran = null): User
{
    $user = User::factory()->create(['company_id' => $company->id, 'name' => $label]);
    $role = Role::firstOrCreate(
        ['slug' => $peran ?? 'peran-'.strtolower($label)],
        ['name' => $peran ?? 'Peran '.$label]
    );

    foreach (['view-usulan', 'create-usulan', 'edit-usulan', 'respond-usulan', 'create-penawaran', 'edit-penawaran'] as $slug) {
        $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Trade Flow']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
    }

    // Seperti migrasi izin lihat-semua: role admin_project memegangnya.
    if ($peran === 'admin_project') {
        $lihatSemua = Permission::firstOrCreate(['slug' => 'view-all-permohonan'], ['name' => 'Lihat Semua Permohonan Harga', 'group' => 'Usulan Penawaran']);
        $role->permissions()->syncWithoutDetaching([$lihatSemua->id]);
    }

    $user->roles()->attach($role->id);

    return $user;
}

function penerimaKirim($test, User $pembeli, Company $tujuan, string $judul, ?User $penerima = null)
{
    return $test->actingAs($pembeli)->post(route('penawaran-harga.store'), array_filter([
        'target_company_id' => $tujuan->id,
        'target_user_id' => $penerima?->id,
        'judul' => $judul,
        'jenis_transaksi' => 'barang',
        'deskripsi' => 'Uji penerima',
        'status' => 'menunggu',
    ], fn ($v) => $v !== null));
}

function penerimaSkenario(): array
{
    $cv = Company::create(['code' => 'CV-PNR', 'name' => 'CV Peminta']);
    $pt = Company::create(['code' => 'PT-PNR', 'name' => 'PT Penjual']);

    return [
        'cv' => $cv,
        'pt' => $pt,
        'pembeli' => penerimaUser($cv, 'Pembeli'),
        'akhmad' => penerimaUser($pt, 'Akhmad'),
        'afif' => penerimaUser($pt, 'Afif'),
        'zainni' => penerimaUser($pt, 'Zainni', 'admin_project'),
    ];
}

test('form permohonan menawarkan pengguna perusahaan tujuan yang berizin menanggapi', function () {
    $s = penerimaSkenario();

    $response = $this->actingAs($s['pembeli'])->get(route('penawaran-harga.create'))->assertOk();

    $opsi = collect($response->viewData('penerimaOptions')[$s['pt']->id] ?? [])->pluck('name')->all();

    expect($opsi)->toContain('Akhmad', 'Afif', 'Zainni');
});

test('penerima yang dipilih tersimpan dan hanya dia serta admin_project yang dikabari', function () {
    $s = penerimaSkenario();

    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Permohonan Akhmad', $s['akhmad'])->assertRedirect();

    $usulan = UsulanPenawaran::where('judul', 'Permohonan Akhmad')->firstOrFail();
    $this->actingAs($s['pembeli'])->get(route('penawaran-harga.edit', $usulan))->assertOk()->assertSee('Tertuju *');
    $this->actingAs($s['akhmad'])->get(route('penawaran-harga.show', $usulan))->assertOk()->assertSee('Tertuju: Akhmad');

    expect($usulan->target_user_id)->toBe($s['akhmad']->id)
        ->and($s['akhmad']->unreadNotifications()->count())->toBe(1)
        ->and($s['zainni']->unreadNotifications()->count())->toBe(1)
        ->and($s['afif']->unreadNotifications()->count())->toBe(0);
});

test('penerima harus pengguna perusahaan tujuan', function () {
    $s = penerimaSkenario();

    // Pengguna perusahaan peminta sendiri bukan penerima yang sah.
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Salah Alamat', $s['pembeli'])
        ->assertSessionHasErrors('target_user_id');

    expect(UsulanPenawaran::where('judul', 'Salah Alamat')->exists())->toBeFalse();
});

test('permohonan untuk satu orang tidak terlihat oleh user lain, kecuali admin_project dan pihak peminta', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Rahasia Akhmad', $s['akhmad']);
    $usulan = UsulanPenawaran::where('judul', 'Rahasia Akhmad')->firstOrFail();

    // Penerima, admin_project, dan peminta melihat.
    foreach (['akhmad', 'zainni', 'pembeli'] as $who) {
        $this->actingAs($s[$who])->get(route('penawaran-harga.show', $usulan))->assertOk();
        $this->actingAs($s[$who])->get(route('penawaran-harga.index'))->assertSee('Rahasia Akhmad');
    }

    // User lain di perusahaan penjual tidak.
    $this->actingAs($s['afif'])->get(route('penawaran-harga.show', $usulan))->assertForbidden();
    $this->actingAs($s['afif'])->get(route('penawaran-harga.index'))->assertDontSee('Rahasia Akhmad');
});

test('hanya penerima yang bisa menanggapi; admin_project dan user lain hanya melihat', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Tanggapi Akhmad', $s['akhmad']);
    $usulan = UsulanPenawaran::where('judul', 'Tanggapi Akhmad')->firstOrFail();
    $payload = ['tanggapan' => 'Siap', 'status' => 'ditanggapi'];

    $this->actingAs($s['zainni'])->post(route('penawaran-harga.tanggapi', $usulan), $payload)->assertForbidden();
    $this->actingAs($s['afif'])->post(route('penawaran-harga.tanggapi', $usulan), $payload)->assertForbidden();
    expect($usulan->fresh()->status)->toBe('menunggu');

    $this->actingAs($s['akhmad'])->post(route('penawaran-harga.tanggapi', $usulan), $payload)->assertRedirect();

    expect($usulan->fresh()->status)->toBe('ditanggapi')
        ->and($usulan->fresh()->ditanggapi_oleh)->toBe($s['akhmad']->id);
});

test('admin (superadmin) tetap bisa menanggapi sebagai cadangan', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Cadangan Admin', $s['akhmad']);
    $usulan = UsulanPenawaran::where('judul', 'Cadangan Admin')->firstOrFail();
    $admin = penerimaUser($s['pt'], 'Admin PT', 'admin');

    $this->actingAs($admin)
        ->post(route('penawaran-harga.tanggapi', $usulan), ['tanggapan' => 'Ok', 'status' => 'ditanggapi'])
        ->assertRedirect();

    expect($usulan->fresh()->status)->toBe('ditanggapi');
});

test('penerima wajib dipilih saat membuat permohonan', function () {
    $s = penerimaSkenario();

    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Tanpa Penerima')
        ->assertSessionHasErrors(['target_user_id' => 'Pilih penerima permohonan.']);

    expect(UsulanPenawaran::where('judul', 'Tanpa Penerima')->exists())->toBeFalse();
});

test('permohonan lama tanpa penerima tetap milik seluruh perusahaan tujuan', function () {
    $s = penerimaSkenario();
    $usulan = UsulanPenawaran::create([
        'company_id' => $s['cv']->id,
        'target_company_id' => $s['pt']->id,
        'judul' => 'Permohonan Lama',
        'jenis_transaksi' => 'barang',
        'created_by' => $s['pembeli']->id,
        'status' => 'menunggu',
    ]);

    foreach (['akhmad', 'afif', 'zainni'] as $who) {
        $this->actingAs($s[$who])->get(route('penawaran-harga.show', $usulan))->assertOk();
    }

    $this->actingAs($s['afif'])
        ->post(route('penawaran-harga.tanggapi', $usulan), ['tanggapan' => 'Ok', 'status' => 'ditanggapi'])
        ->assertRedirect();
});

test('penanda tugas sidebar hanya menghitung permohonan yang bisa dijawab user itu', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Tugas Akhmad', $s['akhmad']);

    expect(TugasPenawaranHarga::jumlah($s['pt']->id, $s['akhmad']))->toBe(1)
        ->and(TugasPenawaranHarga::jumlah($s['pt']->id, $s['afif']))->toBe(0)
        ->and(TugasPenawaranHarga::jumlah($s['pt']->id, $s['zainni']))->toBe(0);
});

test('penawaran dari permohonan untuk satu orang tidak bocor lewat dokumen Penawaran', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Dokumen Akhmad', $s['akhmad']);
    $usulan = UsulanPenawaran::where('judul', 'Dokumen Akhmad')->firstOrFail();

    $this->actingAs($s['akhmad'])
        ->post(route('penawaran-harga.buat-penawaran', $usulan))
        ->assertRedirect();
    $penawaran = Penawaran::findOrFail($usulan->fresh()->penawaran_id);

    $this->actingAs($s['afif'])->get(route('penawaran.show', $penawaran))->assertForbidden();
    expect(Penawaran::query()->tanpaPermohonanOrangLain($s['afif'], $s['pt']->id)->whereKey($penawaran->id)->exists())->toBeFalse()
        ->and(Penawaran::query()->tanpaPermohonanOrangLain($s['akhmad'], $s['pt']->id)->whereKey($penawaran->id)->exists())->toBeTrue()
        ->and(Penawaran::query()->tanpaPermohonanOrangLain($s['zainni'], $s['pt']->id)->whereKey($penawaran->id)->exists())->toBeTrue();
});

test('admin_project yang bukan penerima melihat halaman sebagai pemantau tanpa tombol tanggapi', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Pantau Akhmad', $s['akhmad']);
    $usulan = UsulanPenawaran::where('judul', 'Pantau Akhmad')->firstOrFail();

    $this->actingAs($s['zainni'])->get(route('penawaran-harga.show', $usulan))
        ->assertOk()
        ->assertSee('Anda memantau sebagai penjual')
        ->assertSee('Menunggu Akhmad')
        ->assertDontSee('Tanggapi Permintaan Harga');

    $this->actingAs($s['akhmad'])->get(route('penawaran-harga.show', $usulan))
        ->assertOk()
        ->assertSee('Tanggapi Permintaan Harga');
});

test('data lama: PIC yang namanya sama dengan pengguna perusahaan tujuan menjadi penerima', function () {
    $s = penerimaSkenario();
    $zaini = User::factory()->create(['company_id' => $s['pt']->id, 'name' => 'Zainni Novena Santi']);
    // Pengguna perusahaan lain bernama sama tidak boleh ikut dicocokkan.
    User::factory()->create(['company_id' => $s['cv']->id, 'name' => 'Zainni Novena Santi']);

    $buat = fn (string $judul, string $picNama) => UsulanPenawaran::create([
        'company_id' => $s['cv']->id,
        'target_company_id' => $s['pt']->id,
        'pic_id' => Pic::create(['company_id' => $s['cv']->id, 'nama' => $picNama, 'instansi' => 'X'])->id,
        'judul' => $judul,
        'jenis_transaksi' => 'barang',
        'created_by' => $s['pembeli']->id,
        'status' => 'ditanggapi',
    ]);
    $cocok = $buat('Lama Zaini', 'Zaini Novena Santi');   // ejaan beda, tetap cocok
    $klien = $buat('Lama Klien', 'Kisworo Rahayu');        // PIC klien luar
    $milik = UsulanPenawaran::create([
        'company_id' => $s['cv']->id, 'target_company_id' => $s['pt']->id, 'target_user_id' => $s['afif']->id,
        'pic_id' => $cocok->pic_id, 'judul' => 'Sudah Punya', 'jenis_transaksi' => 'barang',
        'created_by' => $s['pembeli']->id, 'status' => 'menunggu',
    ]);

    // Tanpa PIC cocok tapi sudah ditanggapi pengguna perusahaan tujuan -> penanggap jadi penerima.
    $ditanggapi = $buat('Lama Ditanggapi', 'Kisworo Rahayu');
    $ditanggapi->update(['ditanggapi_oleh' => $s['akhmad']->id]);
    // Penanggap dari perusahaan lain tidak dipakai; yang belum ditanggapi tetap tanpa penerima.
    $asing = $buat('Lama Asing', 'Rifqi');
    $asing->update(['ditanggapi_oleh' => $s['pembeli']->id]);

    (include database_path('migrations/2026_12_09_100100_backfill_target_user_from_pic.php'))->up();

    expect($cocok->fresh()->target_user_id)->toBe($zaini->id)
        ->and($klien->fresh()->target_user_id)->toBeNull()
        ->and($ditanggapi->fresh()->target_user_id)->toBe($s['akhmad']->id)
        ->and($asing->fresh()->target_user_id)->toBeNull()
        ->and($milik->fresh()->target_user_id)->toBe($s['afif']->id);
});

test('izin lihat-semua menentukan siapa melihat semua permohonan, bukan nama role', function () {
    $s = penerimaSkenario();
    penerimaKirim($this, $s['pembeli'], $s['pt'], 'Untuk Akhmad', $s['akhmad']);
    $usulan = UsulanPenawaran::where('judul', 'Untuk Akhmad')->firstOrFail();

    $pengawas = penerimaUser($s['pt'], 'Pengawas');
    $this->actingAs($pengawas)->get(route('penawaran-harga.show', $usulan))->assertForbidden();

    // Diberi lewat Kelola Roles ke role apa pun -> langsung melihat, tetap tidak bisa menanggapi.
    $izin = Permission::firstOrCreate(['slug' => 'view-all-permohonan'], ['name' => 'Lihat Semua Permohonan Harga']);
    $pengawas->roles()->first()->permissions()->attach($izin->id);

    $this->actingAs($pengawas->fresh())->get(route('penawaran-harga.show', $usulan))->assertOk();
    $this->actingAs($pengawas->fresh())
        ->post(route('penawaran-harga.tanggapi', $usulan), ['tanggapan' => 'x', 'status' => 'ditanggapi'])
        ->assertForbidden();
});

test('migrasi izin lihat-semua membuat izin dan melekatkannya ke admin_project saja', function () {
    $adminProject = Role::firstOrCreate(['slug' => 'admin_project'], ['name' => 'Admin Project']);
    $sales = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales']);

    $migration = require database_path('migrations/2026_12_09_100200_add_view_all_permohonan_permission.php');
    $migration->up();
    $migration->up(); // aman dijalankan dua kali

    $izin = Permission::where('slug', 'view-all-permohonan')->get();

    expect($izin)->toHaveCount(1)
        ->and($adminProject->fresh()->hasPermission('view-all-permohonan'))->toBeTrue()
        ->and($sales->fresh()->hasPermission('view-all-permohonan'))->toBeFalse()
        ->and(DB::table('permission_role')->where('permission_id', $izin->first()->id)->count())->toBe(1);
});
