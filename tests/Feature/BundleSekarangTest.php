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

test('bundle sekarang list shows origin total and sekarang total with sekarang actions', function () {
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
        // dikelola dari sini: edit ke Edit Sekarang, hapus/tambah kembali ke sini
        ->assertSee(route('price_list.edit_sekarang', $product), false)
        ->assertDontSee(route('price_list.edit', $product) . '"', false)
        ->assertSee('Hapus Bundle?')
        ->assertSee(route('price_list.create', ['kembali' => 'sekarang']), false);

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

    $detail = $product->details()->first();
    $komponen = \App\Models\Komponen::create(['company_id' => $product->company_id, 'nama' => 'Terkunci', 'harga' => 100, 'is_active' => true]);
    $rincian = ['nama' => 'X', 'qty' => 1, 'harga' => 1];

    $this->actingAs($user)->get(route('price_list.sekarang'))->assertForbidden();
    $this->actingAs($user)->get(route('price_list.show_sekarang', $product))->assertForbidden();
    $this->actingAs($user)->get(route('price_list.edit_sekarang', $product))->assertForbidden();
    $this->actingAs($user)->post(route('price_list.details.add_sekarang', $product), $rincian)->assertForbidden();
    $this->actingAs($user)->put(route('price_list.details.update_sekarang', [$product, $detail]), $rincian)->assertForbidden();
    $this->actingAs($user)->delete(route('price_list.details.delete_sekarang', [$product, $detail]))->assertForbidden();
    $this->actingAs($user)->delete(route('price_list.destroy_sekarang', $product))->assertForbidden();
    $this->actingAs($user)->get(route('komponen.sekarang'))->assertForbidden();
    $this->actingAs($user)->post(route('komponen.sekarang.store'), ['nama' => 'X', 'harga' => 1])->assertForbidden();
    $this->actingAs($user)->put(route('komponen.sekarang.update', $komponen), ['nama' => 'X', 'harga' => 1])->assertForbidden();
    $this->actingAs($user)->post(route('komponen.sekarang.bulk-import'))->assertForbidden();
    $this->actingAs($user)->delete(route('komponen.sekarang.destroy', $komponen))->assertForbidden();
    $this->actingAs($user)->delete(route('komponen.sekarang.bulk-delete'), ['ids' => [$komponen->id]])->assertForbidden();

    expect($detail->fresh()->harga_sekarang)->toBeNull()
        ->and($komponen->fresh()->harga_sekarang)->toBeNull()
        ->and($komponen->fresh()->harga)->toBe(100)
        ->and(Product::whereKey($product->id)->exists())->toBeTrue()
        ->and($product->details()->count())->toBe(2);

    // Edit Origin tidak menawarkan tab Harga Sekarang
    $this->actingAs($user)->get(route('price_list.edit', $product))
        ->assertOk()
        ->assertDontSee(route('price_list.edit_sekarang', $product), false)
        ->assertDontSee('Bundle Sekarang')
        ->assertDontSee('Harga Sekarang');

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

test('edit bundle sekarang shows both prices and posts to the sekarang routes', function () {
    $user = bundleSekarangUser();
    $product = bundleSekarangProduct();

    $this->actingAs($user)->get(route('price_list.edit_sekarang', $product))
        ->assertOk()
        ->assertSee('Edit Bundle Sekarang')
        ->assertSee('Harga Origin')
        ->assertSee('Harga Sekarang')
        ->assertSee('Rp 1.000.000', false)
        ->assertSee('Rp 1.200.000', false)
        ->assertSee(route('price_list.details.add_sekarang', $product), false)
        ->assertSee(route('price_list.details.update_sekarang', [$product, $product->details()->first()]), false)
        ->assertSee(route('price_list.details.delete_sekarang', [$product, $product->details()->first()]), false)
        ->assertSee('name="kembali" value="sekarang"', false)
        ->assertSee('k.harga_sekarang', false);

    $this->actingAs($user)->get(route('price_list.edit', $product))
        ->assertOk()
        ->assertSee(route('price_list.details.add', $product), false)
        ->assertDontSee(route('price_list.details.add_sekarang', $product), false)
        ->assertSee(route('price_list.edit_sekarang', $product), false);
});

test('bundle item prices are edited separately per page', function () {
    $user = bundleSekarangUser();
    $product = bundleSekarangProduct();
    $radar = $product->details()->where('nama', 'Sensor Radar')->first();

    // Edit Sekarang: hanya harga Sekarang; qty bersama, subtotal origin ikut qty baru
    $this->actingAs($user)
        ->put(route('price_list.details.update_sekarang', [$product, $radar]), [
            'nama' => 'Sensor Radar', 'qty' => 3, 'satuan' => 'Unit', 'harga' => 1300000,
        ])
        ->assertRedirect(route('price_list.edit_sekarang', $product));

    expect($radar->fresh()->only(['qty', 'harga', 'harga_sekarang', 'subtotal']))
        ->toBe(['qty' => '3.00', 'harga' => 1000000, 'harga_sekarang' => 1300000, 'subtotal' => 3000000]);

    // Edit Origin: hanya harga origin
    $this->actingAs($user)
        ->put(route('price_list.details.update', [$product, $radar]), [
            'nama' => 'Sensor Radar', 'qty' => 3, 'satuan' => 'Unit', 'harga' => 900000,
        ])
        ->assertRedirect(route('price_list.edit', $product));

    expect($radar->fresh()->only(['harga', 'harga_sekarang', 'subtotal']))
        ->toBe(['harga' => 900000, 'harga_sekarang' => 1300000, 'subtotal' => 2700000]);

    // Tambah dari Sekarang: origin kosong; dari Origin: Sekarang = origin dinaikkan
    $this->actingAs($user)
        ->post(route('price_list.details.add_sekarang', $product), ['nama' => 'Tiang', 'qty' => 2, 'harga' => 50000]);
    $this->actingAs($user)
        ->post(route('price_list.details.add', $product), ['nama' => 'Baut', 'qty' => 10, 'harga' => 1000]);

    expect(ProductDetail::where('product_id', $product->id)->where('nama', 'Tiang')->first()->only(['harga', 'harga_sekarang', 'subtotal']))
        ->toBe(['harga' => null, 'harga_sekarang' => 50000, 'subtotal' => 0])
        ->and(ProductDetail::where('product_id', $product->id)->where('nama', 'Baut')->first()->only(['harga', 'harga_sekarang', 'subtotal']))
        ->toBe(['harga' => 1000, 'harga_sekarang' => 1200, 'subtotal' => 10000]);

    // Harga satuan bundle di penawaran baru = jumlah harga Sekarang
    // Radar 1.300.000 + Kabel 14.814 + Tiang 50.000 + Baut 1.200
    expect($product->fresh()->load('details')->hargaSatuanSekarang())->toBe(1366014);

    // Item tanpa harga origin tidak tampil di halaman Origin
    $this->actingAs($user)->get(route('price_list.show', $product))
        ->assertOk()
        ->assertSee('Baut')
        ->assertDontSee('Tiang');
    $this->actingAs($user)->get(route('price_list.edit', $product))
        ->assertOk()
        ->assertDontSee('Tiang');

    // AJAX partial dari Edit Sekarang tetap memakai rute Sekarang
    $this->actingAs($user)
        ->delete(route('price_list.details.delete_sekarang', [$product, $radar]), [], ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->assertSee('Total Harga Sekarang')
        ->assertDontSee('Sensor Radar')
        ->assertSee('details/', false)
        ->assertSee('/sekarang/details/', false);
});

test('deleting from bundle origin only clears origin prices and keeps bundle sekarang', function () {
    $user = bundleSekarangUser();
    $biasa = bundleSekarangUser(false);
    $product = bundleSekarangProduct();
    $radar = $product->details()->where('nama', 'Sensor Radar')->first();
    $kabel = $product->details()->where('nama', 'Kabel')->first();
    $radar->update(['harga_sekarang' => 1300000]);

    // Item hanya dari Sekarang, di urutan 3
    $tiang = ProductDetail::create([
        'product_id' => $product->id, 'urutan' => 3, 'nama' => 'Tiang',
        'qty' => 1, 'harga' => null, 'harga_sekarang' => 50000, 'subtotal' => 0,
    ]);

    $this->actingAs($biasa)->get(route('price_list.edit', $product))
        ->assertOk()
        ->assertSee('Item Sensor Radar akan dihapus. Tindakan ini tidak dapat dibatalkan.')
        // (nama bundle uji memuat kata "Sekarang", jadi cek frasa halamannya)
        ->assertDontSee('Bundle Sekarang')
        ->assertDontSee('Harga Sekarang')
        ->assertDontSee('Tiang');

    // Urut ulang dari tab Origin (hanya Kabel dan Radar yang tampil):
    // Tiang tetap di posisi 3.
    $this->actingAs($biasa)
        ->postJson(route('price_list.details.reorder', $product), ['ids' => [$kabel->id, $radar->id]])
        ->assertOk();
    expect($product->details()->orderBy('urutan')->pluck('nama')->all())
        ->toBe(['Kabel', 'Sensor Radar', 'Tiang']);

    // Hapus item di Origin: hanya harga origin yang kosong
    $this->actingAs($biasa)
        ->delete(route('price_list.details.delete', [$product, $radar]), [], ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->assertDontSee('Sensor Radar')
        ->assertSee('Kabel');

    expect($radar->fresh()->only(['harga', 'harga_sekarang', 'subtotal']))
        ->toBe(['harga' => null, 'harga_sekarang' => 1300000, 'subtotal' => 0]);

    $this->actingAs($user)->get(route('price_list.show_sekarang', $product))
        ->assertOk()
        ->assertSee('Sensor Radar')
        ->assertSee('Tiang');

    // Hapus bundle di Origin: hilang dari Bundle Origin, tetap ada di Bundle Sekarang
    $this->actingAs($biasa)
        ->delete(route('price_list.destroy', $product))
        ->assertRedirect(route('price_list.index'));

    expect(Product::whereKey($product->id)->exists())->toBeTrue()
        ->and($product->details()->whereNotNull('harga')->count())->toBe(0)
        // Kabel belum punya harga Sekarang: diisi dari origin dulu (12.345 x 1,2)
        ->and($kabel->fresh()->harga_sekarang)->toBe(14814);

    $this->actingAs($biasa)->get(route('price_list.index'))
        ->assertOk()
        ->assertDontSee('Paket AWLR Sekarang');
    $this->actingAs($user)->get(route('price_list.sekarang'))
        ->assertOk()
        ->assertSee('Paket AWLR Sekarang')
        ->assertSee(route('price_list.destroy_sekarang', $product), false)
        ->assertSee('akan dihapus permanen dari Bundle Sekarang dan Bundle Origin.');

    // Bundle kosong dari Origin langsung terhapus
    $kosong = Product::create(['company_id' => $product->company_id, 'nama' => 'Bundle Kosong', 'is_active' => true]);
    $this->actingAs($biasa)->delete(route('price_list.destroy', $kosong))->assertRedirect(route('price_list.index'));
    expect(Product::whereKey($kosong->id)->exists())->toBeFalse();
});

test('duplicate, save and delete from bundle sekarang return to the sekarang pages', function () {
    $user = bundleSekarangUser();
    $product = bundleSekarangProduct();
    $product->details()->update(['harga_sekarang' => 777]);

    $res = $this->actingAs($user)->post(route('price_list.duplicate', $product), ['kembali' => 'sekarang']);
    $salinan = Product::where('nama', 'Paket AWLR Sekarang (Copy)')->sole();
    $res->assertRedirect(route('price_list.show_sekarang', $salinan));

    expect($salinan->details()->pluck('harga_sekarang')->all())->toBe([777, 777])
        ->and($salinan->details()->pluck('harga')->all())->toBe([1000000, 12345]);

    $this->actingAs($user)
        ->put(route('price_list.update', $salinan), ['nama' => 'Salinan', 'satuan' => 'Paket', 'kembali' => 'sekarang'])
        ->assertRedirect(route('price_list.show_sekarang', $salinan));

    $this->actingAs($user)
        ->delete(route('price_list.destroy_sekarang', $salinan))
        ->assertRedirect(route('price_list.sekarang'));

    expect(Product::whereKey($salinan->id)->exists())->toBeFalse()
        ->and(ProductDetail::where('product_id', $salinan->id)->count())->toBe(0);

    $this->actingAs($user)
        ->post(route('price_list.store'), ['kode' => 'BDL-BARU', 'nama' => 'Bundle Baru', 'satuan' => 'Paket', 'kembali' => 'sekarang'])
        ->assertRedirect(route('price_list.show_sekarang', Product::where('kode', 'BDL-BARU')->value('id')));

    $this->actingAs($user)->get(route('price_list.create', ['kembali' => 'sekarang']))
        ->assertOk()
        ->assertSee('name="kembali" value="sekarang"', false);
});
