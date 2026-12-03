<?php

use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductDetail;
use App\Models\Role;
use App\Models\User;

function bundleSekarangUser(bool $bolehLihatSekarang = true): User
{
    $company = Company::firstOrCreate(['code' => 'BDL-SKR'], ['name' => 'Bundle Uji Co']);
    $user = User::factory()->create(['company_id' => $company->id]);
    $role = Role::create(['name' => 'Bundle Tester ' . uniqid(), 'slug' => 'bundle-tester-' . uniqid()]);
    $permission = Permission::firstOrCreate(
        ['slug' => 'manage-pricelist'],
        ['name' => 'Manage Pricelist', 'group' => 'Price List']
    );
    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id);

    if ($bolehLihatSekarang) {
        hargaSekarangGrant($user);
    }

    return $user;
}

/** Beri izin view-harga-sekarang lewat role tersendiri, seperti di prod. */
function hargaSekarangGrant(User $user): void
{
    $role = Role::create(['name' => 'Akses Harga Sekarang ' . uniqid(), 'slug' => 'akses-harga-sekarang-' . uniqid()]);
    $permission = Permission::firstOrCreate(
        ['slug' => 'view-harga-sekarang'],
        ['name' => 'Lihat Harga Sekarang', 'group' => 'Price List']
    );
    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id);
}

function bundleSekarangProduct(): Product
{
    $product = Product::create([
        'company_id' => Company::where('code', 'BDL-SKR')->value('id'),
        'kode' => 'BDL-SKR-01',
        'nama' => 'Paket AWLR Sekarang',
        'satuan' => 'Paket',
        'is_active' => true,
    ]);

    // 2 x 1.000.000 -> sekarang 1.200.000, subtotal 2.400.000
    ProductDetail::create([
        'product_id' => $product->id, 'urutan' => 1, 'nama' => 'Sensor Radar',
        'qty' => 2, 'satuan' => 'Unit', 'harga' => 1000000, 'subtotal' => 2000000,
    ]);
    // 1 x 12.345 -> sekarang 14.814 (14.814,0), subtotal 14.814
    ProductDetail::create([
        'product_id' => $product->id, 'urutan' => 2, 'nama' => 'Kabel',
        'qty' => 1, 'satuan' => 'Meter', 'harga' => 12345, 'subtotal' => 12345,
    ]);

    return $product;
}

test('bundle sekarang list shows origin total and raised total without naming the percent', function () {
    $user = bundleSekarangUser();
    $product = bundleSekarangProduct();

    $this->actingAs($user)->get(route('price_list.sekarang'))
        ->assertOk()
        ->assertSee('Bundle Sekarang')
        ->assertSee('Paket AWLR Sekarang')
        ->assertSee('Rp 2.012.345', false)
        ->assertSee('Rp 2.414.814', false)
        ->assertSee(route('price_list.show_sekarang', $product), false)
        ->assertDontSee('20%')
        // hanya baca: tidak ada edit/hapus bundle
        ->assertDontSee(route('price_list.edit', $product), false)
        ->assertDontSee('Hapus Bundle?');

    $this->actingAs($user)->get(route('price_list.index'))
        ->assertOk()
        ->assertSee('Bundle Origin')
        ->assertSee(route('price_list.sekarang'), false);
});

test('bundle sekarang detail shows each item with origin and raised price', function () {
    $user = bundleSekarangUser();
    $product = bundleSekarangProduct();

    $this->actingAs($user)->get(route('price_list.show_sekarang', $product))
        ->assertOk()
        ->assertSee('Sensor Radar')
        ->assertSee('Rp 1.000.000', false)
        ->assertSee('Rp 1.200.000', false)
        ->assertSee('Rp 2.400.000', false)
        ->assertSee('Rp 14.814', false)
        ->assertSee('Rp 2.414.814', false)
        ->assertDontSee('20%');

    // data bundle tidak berubah
    expect(ProductDetail::where('product_id', $product->id)->pluck('harga')->all())
        ->toBe([1000000, 12345]);

    $this->actingAs($user)->get(route('price_list.show', $product))
        ->assertOk()
        ->assertSee(route('price_list.show_sekarang', $product), false);
});

test('pricelist users without view-harga-sekarang only see origin prices', function () {
    $user = bundleSekarangUser(false);
    $product = bundleSekarangProduct();

    $this->actingAs($user)->get(route('price_list.sekarang'))->assertForbidden();
    $this->actingAs($user)->get(route('price_list.show_sekarang', $product))->assertForbidden();
    $this->actingAs($user)->get(route('komponen.sekarang'))->assertForbidden();

    // halaman origin tetap terbuka, tanpa tab/menu menuju harga Sekarang
    $this->actingAs($user)->get(route('price_list.index'))
        ->assertOk()
        ->assertSee('Paket AWLR Sekarang')
        ->assertDontSee(route('price_list.sekarang'), false)
        ->assertDontSee(route('komponen.sekarang'), false)
        ->assertDontSee('Bundle Sekarang')
        ->assertDontSee('Komponen Sekarang');

    $this->actingAs($user)->get(route('price_list.show', $product))
        ->assertOk()
        ->assertDontSee(route('price_list.show_sekarang', $product), false);

    $this->actingAs($user)->get(route('komponen.index'))
        ->assertOk()
        ->assertSee('Komponen Origin')
        ->assertDontSee(route('komponen.sekarang'), false)
        ->assertDontSee('Komponen Sekarang');
});
