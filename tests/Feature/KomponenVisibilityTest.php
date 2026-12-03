<?php

use App\Models\Company;
use App\Models\Komponen;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

function komponenTestCompany(string $code): Company
{
    return Company::firstOrCreate(
        ['code' => $code],
        ['name' => 'Komponen Company ' . $code]
    );
}

function komponenUserWithPricelistPermission(Company $company): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    $role = Role::create([
        'name' => 'Komponen Tester ' . uniqid(),
        'slug' => 'komponen-tester-' . uniqid(),
    ]);
    $permission = Permission::firstOrCreate(
        ['slug' => 'manage-pricelist'],
        ['name' => 'Manage Pricelist', 'group' => 'Price List']
    );

    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id);

    return $user;
}

test('komponen api returns active components from every company', function () {
    $companyOne = komponenTestCompany('KOMP-ONE');
    $companyTwo = komponenTestCompany('KOMP-TWO');
    $user = komponenUserWithPricelistPermission($companyTwo);

    Komponen::create([
        'company_id' => $companyOne->id,
        'kode' => 'ACTIVE-ONE',
        'nama' => 'Active Company One',
        'satuan' => 'Unit',
        'harga' => 1000,
        'is_active' => true,
    ]);
    Komponen::create([
        'company_id' => $companyTwo->id,
        'kode' => 'ACTIVE-TWO',
        'nama' => 'Active Company Two',
        'satuan' => 'Unit',
        'harga' => 2000,
        'is_active' => true,
    ]);
    Komponen::create([
        'company_id' => $companyOne->id,
        'kode' => 'INACTIVE-ONE',
        'nama' => 'Inactive Company One',
        'satuan' => 'Unit',
        'harga' => 3000,
        'is_active' => false,
    ]);

    $response = $this->actingAs($user)->getJson(route('api.komponen.list'));

    $response->assertOk();
    $names = collect($response->json())->pluck('nama');

    expect($names)->toContain('Active Company One')
        ->and($names)->toContain('Active Company Two')
        ->and($names)->not->toContain('Inactive Company One');
});

test('komponen index shows management actions for active components from every company', function () {
    $companyOne = komponenTestCompany('KOMP-IDX-ONE');
    $companyTwo = komponenTestCompany('KOMP-IDX-TWO');
    $user = komponenUserWithPricelistPermission($companyTwo);

    $foreignActive = Komponen::create([
        'company_id' => $companyOne->id,
        'kode' => 'IDX-ACTIVE-ONE',
        'nama' => 'Index Active Company One',
        'satuan' => 'Unit',
        'harga' => 1000,
        'is_active' => true,
    ]);
    $ownedActive = Komponen::create([
        'company_id' => $companyTwo->id,
        'kode' => 'IDX-ACTIVE-TWO',
        'nama' => 'Index Active Company Two',
        'satuan' => 'Unit',
        'harga' => 2000,
        'is_active' => true,
    ]);
    Komponen::create([
        'company_id' => $companyOne->id,
        'kode' => 'IDX-INACTIVE-ONE',
        'nama' => 'Index Inactive Company One',
        'satuan' => 'Unit',
        'harga' => 3000,
        'is_active' => false,
    ]);

    $response = $this->actingAs($user)->get(route('komponen.index'));

    $response->assertOk()
        ->assertSee('Index Active Company One')
        ->assertSee('Index Active Company Two')
        ->assertDontSee('Index Inactive Company One')
        ->assertSee("data-id=\"{$foreignActive->id}\"", false)
        ->assertSee("data-id=\"{$ownedActive->id}\"", false);
});

function komponenSekarangUser(Company $company): User
{
    $user = komponenUserWithPricelistPermission($company);
    $roleSekarang = Role::create(['name' => 'Akses Harga Sekarang', 'slug' => 'akses-harga-sekarang-' . uniqid()]);
    $roleSekarang->permissions()->attach(Permission::firstOrCreate(
        ['slug' => 'view-harga-sekarang'],
        ['name' => 'Lihat Harga Sekarang', 'group' => 'Price List']
    )->id);
    $user->roles()->attach($roleSekarang->id);

    return $user;
}

test('komponen sekarang page shows origin as comparison and manages the sekarang price', function () {
    $company = komponenTestCompany('KOMP-NAIK');
    $user = komponenSekarangUser($company);

    // harga_sekarang belum diisi: tampil origin dinaikkan.
    // 56.194.737 x 1,2 = 67.433.684,4 -> dibulatkan ke 67.433.684
    $komponen = Komponen::create([
        'company_id' => $company->id,
        'kode' => 'NAIK-ONE',
        'nama' => 'Datalogger Naik',
        'satuan' => 'Unit',
        'harga' => 56194737,
        'is_active' => true,
    ]);
    Komponen::create([
        'company_id' => $company->id,
        'kode' => 'NAIK-OFF',
        'nama' => 'Komponen Naik Nonaktif',
        'satuan' => 'Unit',
        'harga' => 1000,
        'is_active' => false,
    ]);

    expect(Komponen::hargaSekarangDari(56194737))->toBe(67433684)
        ->and($komponen->hargaSekarang())->toBe(67433684);

    $this->actingAs($user)->get(route('komponen.sekarang'))
        ->assertOk()
        ->assertSee('Komponen Sekarang')
        ->assertSee('Harga Origin')
        ->assertSee('Harga Sekarang')
        ->assertDontSee('20%')
        ->assertSee('Datalogger Naik')
        ->assertSee('Rp 56.194.737')
        ->assertSee('Rp 67.433.684')
        ->assertDontSee('Komponen Naik Nonaktif')
        // bisa dikelola: edit memakai harga Sekarang, form ke rute Sekarang
        ->assertSee("data-id=\"{$komponen->id}\"", false)
        ->assertSee('data-harga="67433684"', false)
        ->assertSee(route('komponen.sekarang.store'), false)
        ->assertSee(route('komponen.sekarang.bulk-import'), false)
        ->assertSee(url('/komponen/sekarang'), false);

    $this->actingAs($user)->get(route('komponen.index'))
        ->assertOk()
        ->assertSee('Komponen Origin')
        ->assertSee('data-harga="56194737"', false)
        ->assertSee(route('komponen.sekarang'), false)
        ->assertDontSee('20%');
});

test('editing one price never touches the other price', function () {
    $company = komponenTestCompany('KOMP-PISAH');
    $user = komponenSekarangUser($company);

    $komponen = Komponen::create([
        'company_id' => $company->id,
        'kode' => 'PISAH-1',
        'nama' => 'Sensor Pisah',
        'satuan' => 'Unit',
        'harga' => 1000000,
        'harga_sekarang' => 1200000,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->put(route('komponen.sekarang.update', $komponen), [
            'kode' => 'PISAH-1', 'nama' => 'Sensor Pisah Baru', 'satuan' => 'Unit',
            'harga' => 1500000, 'is_active' => 1,
        ])
        ->assertRedirect(route('komponen.sekarang'));

    expect($komponen->fresh()->only(['nama', 'harga', 'harga_sekarang']))
        ->toBe(['nama' => 'Sensor Pisah Baru', 'harga' => 1000000, 'harga_sekarang' => 1500000]);

    $this->actingAs($user)
        ->put(route('komponen.update', $komponen), [
            'kode' => 'PISAH-1', 'nama' => 'Sensor Pisah Baru', 'satuan' => 'Unit',
            'harga' => 900000, 'is_active' => 1,
        ])
        ->assertRedirect(route('komponen.index'));

    expect($komponen->fresh()->only(['harga', 'harga_sekarang']))
        ->toBe(['harga' => 900000, 'harga_sekarang' => 1500000]);
});

test('new components get prices by the page they are added from', function () {
    $company = komponenTestCompany('KOMP-BARU');
    $user = komponenSekarangUser($company);

    $this->actingAs($user)
        ->post(route('komponen.sekarang.store'), ['kode' => 'BARU-SKR', 'nama' => 'Baru Sekarang', 'harga' => 5000])
        ->assertRedirect(route('komponen.sekarang'));
    $this->actingAs($user)
        ->post(route('komponen.store'), ['kode' => 'BARU-ORI', 'nama' => 'Baru Origin', 'harga' => 1000])
        ->assertRedirect(route('komponen.index'));

    // dari Sekarang: origin kosong; dari Origin: Sekarang terisi origin dinaikkan
    expect(Komponen::where('kode', 'BARU-SKR')->first()->only(['harga', 'harga_sekarang']))
        ->toBe(['harga' => null, 'harga_sekarang' => 5000])
        ->and(Komponen::where('kode', 'BARU-ORI')->first()->only(['harga', 'harga_sekarang']))
        ->toBe(['harga' => 1000, 'harga_sekarang' => 1200]);

    // Komponen tanpa harga origin tidak tampil di Komponen Origin
    $this->actingAs($user)->get(route('komponen.index'))
        ->assertOk()
        ->assertSee('Baru Origin')
        ->assertDontSee('Baru Sekarang')
        ->assertDontSee('Rp 0');

    $this->actingAs($user)->get(route('komponen.sekarang'))
        ->assertOk()
        ->assertSee('Baru Sekarang')
        ->assertSee('Baru Origin');
});

test('csv import fills only the price of the importing page', function () {
    $company = komponenTestCompany('KOMP-IMPOR');
    $user = komponenSekarangUser($company);

    Komponen::create([
        'company_id' => $company->id,
        'kode' => 'IMP-1',
        'nama' => 'Lama',
        'harga' => 1000,
        'harga_sekarang' => 1200,
        'is_active' => true,
    ]);

    $csv = "nama,kode,satuan,harga\nLama Diubah,IMP-1,Unit,\"2,500\"\nImpor Baru,IMP-2,Unit,7000\n";

    $this->actingAs($user)
        ->post(route('komponen.sekarang.bulk-import'), [
            'csv_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('komponen.csv', $csv),
        ])
        ->assertRedirect(route('komponen.sekarang'));

    expect(Komponen::where('kode', 'IMP-1')->first()->only(['nama', 'harga', 'harga_sekarang']))
        ->toBe(['nama' => 'Lama Diubah', 'harga' => 1000, 'harga_sekarang' => 2500])
        ->and(Komponen::where('kode', 'IMP-2')->first()->only(['harga', 'harga_sekarang']))
        ->toBe(['harga' => null, 'harga_sekarang' => 7000]);
});

test('deleting from komponen origin only clears the origin price and keeps sekarang', function () {
    $company = komponenTestCompany('KOMP-HAPUS');
    $user = komponenSekarangUser($company);
    $biasa = komponenUserWithPricelistPermission($company);

    $satu = Komponen::create(['company_id' => $company->id, 'kode' => 'HPS-1', 'nama' => 'Hapus Satu', 'harga' => 1000, 'harga_sekarang' => 1500, 'is_active' => true]);
    $dua = Komponen::create(['company_id' => $company->id, 'kode' => 'HPS-2', 'nama' => 'Hapus Dua', 'harga' => 2000, 'is_active' => true]);
    $tiga = Komponen::create(['company_id' => $company->id, 'kode' => 'HPS-3', 'nama' => 'Hapus Tiga', 'harga' => 3000, 'harga_sekarang' => 3300, 'is_active' => true]);

    // Pengguna tanpa izin Sekarang tidak tahu soal Sekarang, tapi datanya tetap aman
    $this->actingAs($biasa)->get(route('komponen.index'))
        ->assertOk()
        ->assertSee('Komponen Hapus Satu akan dihapus. Tindakan ini tidak dapat dibatalkan.')
        ->assertDontSee('Sekarang');

    $this->actingAs($biasa)
        ->delete(route('komponen.destroy', $satu))
        ->assertRedirect(route('komponen.index'));
    // harga Sekarang kosong diisi dari origin sebelum origin dikosongkan
    $this->actingAs($biasa)
        ->delete(route('komponen.bulk-delete'), ['ids' => [$dua->id]])
        ->assertRedirect(route('komponen.index'));

    expect($satu->fresh()->only(['harga', 'harga_sekarang']))->toBe(['harga' => null, 'harga_sekarang' => 1500])
        ->and($dua->fresh()->only(['harga', 'harga_sekarang']))->toBe(['harga' => null, 'harga_sekarang' => 2400]);

    $this->actingAs($user)->get(route('komponen.index'))
        ->assertOk()
        ->assertDontSee('Hapus Satu')
        ->assertDontSee('Hapus Dua')
        ->assertSee('akan dihapus dari Komponen Origin saja dan tetap ada di Komponen Sekarang.');
    $this->actingAs($user)->get(route('komponen.sekarang'))
        ->assertOk()
        ->assertSee('Hapus Satu')
        ->assertSee('Hapus Dua')
        ->assertSee(route('komponen.sekarang.destroy', $satu), false)
        ->assertSee(route('komponen.sekarang.bulk-delete'), false)
        ->assertSee('akan dihapus permanen dari Komponen Sekarang dan Komponen Origin.');

    // Kode yang sama ditambahkan lagi di Origin: komponen lama kembali ke Origin
    $this->actingAs($biasa)
        ->post(route('komponen.store'), ['kode' => 'HPS-1', 'nama' => 'Hapus Satu Lagi', 'harga' => 1100])
        ->assertRedirect(route('komponen.index'))
        ->assertSessionHasNoErrors();
    expect($satu->fresh()->only(['nama', 'harga', 'harga_sekarang']))
        ->toBe(['nama' => 'Hapus Satu Lagi', 'harga' => 1100, 'harga_sekarang' => 1500])
        ->and(Komponen::where('kode', 'HPS-1')->count())->toBe(1);

    // Hapus di Sekarang: hilang dari keduanya
    $this->actingAs($user)
        ->delete(route('komponen.sekarang.destroy', $satu))
        ->assertRedirect(route('komponen.sekarang'));
    $this->actingAs($user)
        ->delete(route('komponen.sekarang.bulk-delete'), ['ids' => [$dua->id, $tiga->id]])
        ->assertRedirect(route('komponen.sekarang'));

    expect(Komponen::whereIn('id', [$satu->id, $dua->id, $tiga->id])->count())->toBe(0);
});

test('user with pricelist permission can update and delete components from another company', function () {
    $companyOne = komponenTestCompany('KOMP-CRUD-ONE');
    $companyTwo = komponenTestCompany('KOMP-CRUD-TWO');
    $user = komponenUserWithPricelistPermission($companyTwo);

    $foreignComponent = Komponen::create([
        'company_id' => $companyOne->id,
        'kode' => 'SHARED-EDIT',
        'nama' => 'Shared Component',
        'satuan' => 'Unit',
        'harga' => 1000,
        'is_active' => true,
    ]);
    $foreignBulkComponent = Komponen::create([
        'company_id' => $companyOne->id,
        'kode' => 'SHARED-BULK-DELETE',
        'nama' => 'Shared Bulk Component',
        'satuan' => 'Unit',
        'harga' => 2000,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->put(route('komponen.update', $foreignComponent), [
            'kode' => 'SHARED-EDIT',
            'nama' => 'Shared Component Updated',
            'satuan' => 'Unit',
            'harga' => 1500,
            'is_active' => true,
        ])
        ->assertRedirect(route('komponen.index'));

    expect($foreignComponent->fresh()->nama)->toBe('Shared Component Updated')
        ->and($foreignComponent->fresh()->harga)->toBe(1500);

    $this->actingAs($user)
        ->delete(route('komponen.bulk-delete'), ['ids' => [$foreignBulkComponent->id]])
        ->assertRedirect(route('komponen.index'));

    // Hapus di Origin hanya mengosongkan harga origin
    expect($foreignBulkComponent->fresh()->harga)->toBeNull();

    $this->actingAs($user)
        ->delete(route('komponen.destroy', $foreignComponent))
        ->assertRedirect(route('komponen.index'));

    expect($foreignComponent->fresh()->harga)->toBeNull();

    $this->actingAs($user)->get(route('komponen.index'))
        ->assertOk()
        ->assertDontSee('Shared Component Updated')
        ->assertDontSee('Shared Bulk Component');
});
