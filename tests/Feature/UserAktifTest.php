<?php

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PenerimaNotifikasi;
use Illuminate\Support\Facades\Hash;

function userAktifPengelola(Company $company, bool $admin = false): User
{
    $role = $admin
        ? Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])
        : Role::create(['name' => 'Pengelola User', 'slug' => 'pengelola-user-' . uniqid()]);

    if (! $admin) {
        $izin = Permission::firstOrCreate(
            ['slug' => 'manage-users'],
            ['name' => 'Kelola Users', 'group' => 'User Management']
        );
        $role->permissions()->syncWithoutDetaching([$izin->id]);
    }

    $user = User::factory()->create(['company_id' => $company->id]);
    $user->roles()->attach($role->id);

    return $user;
}

function userAktifPerusahaan(): Company
{
    return Company::create(['code' => 'AKT' . uniqid(), 'name' => 'Aktif Test Company']);
}

test('new and existing accounts are active by default', function () {
    $user = User::factory()->create();

    expect($user->fresh()->is_active)->toBeTrue();
});

test('an inactive account cannot log in and is told why only with the right password', function () {
    $user = User::factory()->create(['is_active' => false, 'password' => Hash::make('rahasia-123')]);

    $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'rahasia-123'])
        ->assertSessionHasErrors(['email' => 'Akun ini nonaktif. Hubungi admin.']);
    $this->assertGuest();

    // Kata sandi salah: pesan biasa, jangan bocorkan bahwa akunnya nonaktif
    $this->post('/login', ['email' => $user->email, 'password' => 'salah'])
        ->assertSessionHasErrors(['email' => trans('auth.failed')]);
    $this->assertGuest();
});

test('an active account still logs in', function () {
    $user = User::factory()->create(['password' => Hash::make('rahasia-123')]);

    $this->post('/login', ['email' => $user->email, 'password' => 'rahasia-123']);

    $this->assertAuthenticatedAs($user);
});

test('deactivating an account ends its running session on the next request', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/profile')->assertOk();

    $user->forceFill(['is_active' => false])->save();

    $this->get('/profile')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Akun ini nonaktif. Hubungi admin.']);
    $this->assertGuest();
});

test('an inactive account cannot use an mcp token', function () {
    $user = User::factory()->create(['is_active' => false]);
    $token = $user->createToken('uji')->plainTextToken;

    $this->withToken($token)->postJson('/mcp/penawaran', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
    ])->assertForbidden()->assertJson(['message' => 'Akun nonaktif.']);
});

test('a user manager can switch an account off and on from the edit form', function () {
    $company = userAktifPerusahaan();
    $pengelola = userAktifPengelola($company);
    $target = User::factory()->create(['company_id' => $company->id]);
    $role = Role::create(['name' => 'Staf', 'slug' => 'staf-' . uniqid()]);
    $target->roles()->attach($role->id);

    $form = fn (array $tambahan) => array_merge([
        'name' => $target->name,
        'email' => $target->email,
        'roles' => [$role->id],
        'company_id' => $company->id,
    ], $tambahan);

    // Checkbox mati tidak mengirim apa-apa
    $this->actingAs($pengelola)->put(route('users.update', $target), $form([]))
        ->assertRedirect(route('users.index'));
    expect($target->fresh()->is_active)->toBeFalse();

    $this->put(route('users.update', $target), $form(['is_active' => '1']))
        ->assertRedirect(route('users.index'));
    expect($target->fresh()->is_active)->toBeTrue();
});

test('the user list shows the status of every account', function () {
    $company = userAktifPerusahaan();
    $pengelola = userAktifPengelola($company);
    User::factory()->create(['company_id' => $company->id, 'name' => 'Orang Aktif']);
    User::factory()->create(['company_id' => $company->id, 'name' => 'Orang Nonaktif', 'is_active' => false]);

    $this->actingAs($pengelola)->get(route('users.index'))
        ->assertOk()
        ->assertSee('Orang Aktif')
        ->assertSee('Orang Nonaktif')
        ->assertSee('>Nonaktif</span>', false)
        ->assertSee('>Aktif</span>', false);
});

test('a user cannot deactivate their own account', function () {
    $company = userAktifPerusahaan();
    $pengelola = userAktifPengelola($company);
    $role = $pengelola->roles->first();

    $this->actingAs($pengelola)->from(route('users.edit', $pengelola))
        ->put(route('users.update', $pengelola), [
            'name' => $pengelola->name,
            'email' => $pengelola->email,
            'roles' => [$role->id],
            'company_id' => $company->id,
        ])
        ->assertSessionHasErrors(['is_active' => 'Tidak bisa menonaktifkan akun sendiri.']);

    expect($pengelola->fresh()->is_active)->toBeTrue();
});

test('only an admin can switch an admin account off', function () {
    $company = userAktifPerusahaan();
    $pengelola = userAktifPengelola($company);
    $admin = userAktifPengelola($company, admin: true);
    $role = Role::create(['name' => 'Staf', 'slug' => 'staf-' . uniqid()]);

    $form = [
        'name' => $admin->name,
        'email' => $admin->email,
        'roles' => [$role->id],
        'company_id' => $company->id,
    ];

    $this->actingAs($pengelola)->put(route('users.update', $admin), $form)->assertForbidden();
    expect($admin->fresh()->is_active)->toBeTrue();
});

test('inactive users are left out of the notification recipients', function () {
    $company = userAktifPerusahaan();
    $aktif = User::factory()->create(['company_id' => $company->id]);
    User::factory()->create(['company_id' => $company->id, 'is_active' => false]);

    $penerima = PenerimaNotifikasi::diPerusahaan($company->id, 'respond-usulan');

    expect($penerima->pluck('id')->all())->toBe([$aktif->id]);
});

test('form pickers hide inactive users but keep the ones already in use', function () {
    $company = userAktifPerusahaan();
    $aktif = User::factory()->create(['company_id' => $company->id]);
    $nonaktifLama = User::factory()->create(['company_id' => $company->id, 'is_active' => false]);
    $nonaktifLain = User::factory()->create(['company_id' => $company->id, 'is_active' => false]);

    $pemilih = new class extends Controller {
        public function daftar(int $companyId, array $tetapSertakan = []): array
        {
            return $this->companyUsersQuery($companyId, $tetapSertakan)->orderBy('id')->pluck('id')->all();
        }
    };

    expect($pemilih->daftar($company->id))->toBe([$aktif->id])
        ->and($pemilih->daftar($company->id, [$nonaktifLama->id, null]))->toBe([$aktif->id, $nonaktifLama->id])
        ->and($pemilih->daftar($company->id, [$nonaktifLama->id]))->not->toContain($nonaktifLain->id);
});
