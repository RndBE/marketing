<?php

use App\Http\Controllers\PenawaranHargaController;
use App\Models\Company;
use App\Models\DocNumber;
use App\Models\Penawaran;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductDetail;
use App\Models\Role;
use App\Models\User;
use App\Models\UsulanItem;
use App\Models\UsulanPenawaran;

/**
 * Dokumen baru yang memilih bundle memakai harga Sekarang (origin price list
 * dinaikkan), sedangkan data bundle sendiri tetap harga origin.
 */
function bhsCompany(): Company
{
    return Company::firstOrCreate(['code' => 'BHS'], ['name' => 'Bundle Harga Sekarang Co']);
}

function bhsUser(array $permissions): User
{
    $user = User::factory()->create(['company_id' => bhsCompany()->id]);
    $role = Role::create(['name' => 'BHS Tester ' . uniqid(), 'slug' => 'bhs-tester-' . uniqid()]);
    foreach ($permissions as $slug) {
        $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Uji'])->id);
    }
    $user->roles()->attach($role->id);

    return $user;
}

function bhsBundle(): Product
{
    $bundle = Product::create([
        'company_id' => bhsCompany()->id, 'kode' => 'BHS-01', 'nama' => 'Paket BHS',
        'satuan' => 'Paket', 'is_active' => true,
    ]);
    // origin 10.000.000 -> Sekarang 12.000.000
    ProductDetail::create(['product_id' => $bundle->id, 'urutan' => 1, 'nama' => 'Logger', 'qty' => 1, 'satuan' => 'Unit', 'harga' => 10_000_000, 'subtotal' => 10_000_000]);
    // harga kosong, subtotal 3.000.000 / qty 2 = 1.500.000 origin -> Sekarang 1.800.000
    ProductDetail::create(['product_id' => $bundle->id, 'urutan' => 2, 'nama' => 'Sensor', 'qty' => 2, 'satuan' => 'Unit', 'harga' => 0, 'subtotal' => 3_000_000]);

    return $bundle;
}

test('usulan form prefills a chosen bundle with the Sekarang unit price', function () {
    $user = bhsUser(['view-usulan', 'create-usulan']);
    $bundle = bhsBundle();

    $this->actingAs($user)->get(route('usulan.create'))
        ->assertOk()
        ->assertViewHas('bundleProducts', function (array $bundles) use ($bundle) {
            $row = collect($bundles)->firstWhere('id', $bundle->id);

            // dulu 10.000.000 + 1.500.000 = 11.500.000
            return $row['unit_price'] === 12_000_000 + 1_800_000;
        });

    expect($bundle->fresh()->details->pluck('harga')->all())->toBe([10_000_000, 0]);
});

test('penawaran made from an usulan copies bundle details at the Sekarang price', function () {
    $user = bhsUser([]);
    $bundle = bhsBundle();
    $company = bhsCompany();

    $usulan = UsulanPenawaran::create([
        'company_id' => $company->id, 'judul' => 'Usulan BHS', 'jenis_transaksi' => 'barang',
        'status' => 'disetujui', 'penawaran_status' => 'none', 'created_by' => $user->id,
    ]);
    UsulanItem::create([
        'usulan_id' => $usulan->id, 'product_id' => $bundle->id, 'tipe' => 'bundle', 'urutan' => 1,
        'judul' => 'Paket BHS', 'qty' => 1, 'satuan' => 'Paket', 'harga' => 0, 'subtotal' => 0,
    ]);

    $doc = DocNumber::create([
        'company_id' => $company->id, 'prefix' => 'SPH04', 'doc_type' => 'penawaran', 'user_code' => 'BHS',
        'seq' => 1, 'month' => 12, 'year' => 2026, 'doc_no' => '001/SPH04/BHS/XII/2026',
    ]);
    $penawaran = Penawaran::create([
        'company_id' => $company->id, 'id_user' => $user->id, 'doc_number_id' => $doc->id,
        'judul' => 'Usulan BHS', 'date_created' => now()->timestamp, 'date_updated' => now()->timestamp,
    ]);

    $copy = new ReflectionMethod(PenawaranHargaController::class, 'copyUsulanItemsToPenawaran');
    $copy->invoke(app(PenawaranHargaController::class), $usulan, $penawaran);

    $item = $penawaran->items()->with('details')->sole();
    expect($item->details->pluck('harga')->all())->toBe([12_000_000, 0])
        ->and($item->details->first()->subtotal)->toBe(12_000_000);
});
