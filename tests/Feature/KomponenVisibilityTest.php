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

test('komponen sekarang view shows origin price and the raised price without naming the percent', function () {
    $company = komponenTestCompany('KOMP-NAIK');
    $user = komponenUserWithPricelistPermission($company);
    $roleSekarang = Role::create(['name' => 'Akses Harga Sekarang', 'slug' => 'akses-harga-sekarang-' . uniqid()]);
    $roleSekarang->permissions()->attach(Permission::firstOrCreate(
        ['slug' => 'view-harga-sekarang'],
        ['name' => 'Lihat Harga Sekarang', 'group' => 'Price List']
    )->id);
    $user->roles()->attach($roleSekarang->id);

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

    // 56.194.737 x 1,2 = 67.433.684,4 -> dibulatkan ke 67.433.684
    expect($komponen->hargaNaik())->toBe(67433684);

    $this->actingAs($user)->get(route('komponen.sekarang'))
        ->assertOk()
        ->assertSee('Komponen Sekarang')
        ->assertSee('Harga Sekarang')
        ->assertDontSee('20%')
        ->assertSee('Datalogger Naik')
        ->assertSee('Rp 56.194.737')
        ->assertSee('Rp 67.433.684')
        ->assertDontSee('Komponen Naik Nonaktif')
        // hanya baca: tidak ada tombol edit/hapus komponen
        ->assertDontSee("data-id=\"{$komponen->id}\"", false)
        ->assertDontSee(route('komponen.destroy', $komponen), false);

    $this->actingAs($user)->get(route('komponen.index'))
        ->assertOk()
        ->assertSee('Komponen Origin')
        ->assertSee(route('komponen.sekarang'), false)
        ->assertDontSee('20%');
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

    $this->assertDatabaseMissing('komponen', ['id' => $foreignBulkComponent->id]);

    $this->actingAs($user)
        ->delete(route('komponen.destroy', $foreignComponent))
        ->assertRedirect(route('komponen.index'));

    $this->assertDatabaseMissing('komponen', ['id' => $foreignComponent->id]);
});
