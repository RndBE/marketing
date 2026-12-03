<?php

use App\Models\AlurPenawaran;
use App\Models\Company;
use App\Models\Komponen;
use App\Models\LangkahAlurPenawaran;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductDetail;
use App\Models\Role;
use App\Models\User;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function mcpSales(Company $company, array $permissionSlugs = ['create-penawaran', 'edit-penawaran']): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    $role = Role::create(['name' => 'Sales '.uniqid(), 'slug' => 'sales-'.uniqid()]);

    foreach ($permissionSlugs as $slug) {
        $role->permissions()->attach(
            Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Penawaran'])->id
        );
    }

    $user->roles()->attach($role->id);

    return $user;
}

function mcpSiapkanKatalog(): array
{
    $company = Company::create(['code' => 'MCP', 'name' => 'PT Uji MCP']);
    $user = mcpSales($company);

    $alur = AlurPenawaran::create([
        'company_id' => $company->id,
        'nama' => 'Alur MCP',
        'berlaku_untuk' => 'penawaran',
        'status' => 'aktif',
        'dibuat_oleh' => $user->id,
    ]);
    LangkahAlurPenawaran::create([
        'alur_penawaran_id' => $alur->id,
        'no_langkah' => 1,
        'nama_langkah' => 'Approve',
        'user_id' => null,
        'harus_semua' => 0,
    ]);

    $bundle = Product::create(['company_id' => $company->id, 'kode' => 'BE-AWLR', 'nama' => 'Beacon Data logger AWLR', 'satuan' => 'Paket', 'is_active' => true]);
    // Harga Sekarang tersimpan: bundle 36jt + 2 x 6jt = 48jt per unit (origin 40jt).
    ProductDetail::create(['product_id' => $bundle->id, 'urutan' => 1, 'nama' => 'Datalogger BL-110', 'qty' => 1, 'satuan' => 'Unit', 'harga' => 30_000_000, 'harga_sekarang' => 36_000_000, 'subtotal' => 30_000_000]);
    ProductDetail::create(['product_id' => $bundle->id, 'urutan' => 2, 'nama' => 'Sensor Radar', 'qty' => 2, 'satuan' => 'Unit', 'harga' => 5_000_000, 'harga_sekarang' => 6_000_000, 'subtotal' => 10_000_000]);

    // Sengaja bukan origin x 1,2 (1,8jt): membuktikan yang dipakai harga Sekarang tersimpan.
    $komponen = Komponen::create(['company_id' => $company->id, 'kode' => 'MPPT-30A', 'nama' => 'MPPT Solar Charger 30A', 'satuan' => 'Unit', 'harga' => 1_500_000, 'harga_sekarang' => 1_750_000, 'is_active' => true]);

    return [$company, $user, $bundle, $komponen];
}
