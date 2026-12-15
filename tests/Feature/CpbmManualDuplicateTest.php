<?php

use App\Models\Cpbm;
use App\Models\Region;
use Illuminate\Foundation\Testing\DatabaseTransactions;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->admin = createAdminUser('admin-cpbm-manual@cirebon-rtlh.test', 'Admin Manual');

    $this->district = Region::firstOrCreate(
        ['code' => '32.74.03'],
        ['name' => 'Kesambi', 'type' => 'district', 'level' => 1, 'is_active' => true]
    );
    $this->village = Region::firstOrCreate(
        ['code' => '32.74.03.1001'],
        ['name' => 'KARYAMULYA', 'type' => 'village', 'level' => 2, 'parent_id' => $this->district->id, 'is_active' => true]
    );

    Cpbm::create([
        'nik' => '3274011122330001',
        'name' => 'Budi Santoso',
        'address' => 'Karya Bakti RT 01 RW 10',
        'region_id' => $this->village->id,
        'district_id' => $this->district->id,
    ]);
});

test('manual input with an existing NIK is rejected with a clear error', function () {
    $this->actingAs($this->admin)
        ->from(route('cpbm.index'))
        ->post(route('cpbm.store'), [
            'nik' => '3274011122330001',
            'name' => 'Budi Santoso Lagi',
            'address' => 'Karya Bakti RT 01 RW 10',
            'district_id' => $this->district->id,
            'region_id' => $this->village->id,
        ])
        ->assertRedirect(route('cpbm.index'))
        ->assertSessionHasErrors('nik');

    expect(session('errors')->first('nik'))
        ->toContain('sudah terdaftar atas nama Budi Santoso')
        ->toContain('tidak duplikat');

    $this->assertDatabaseCount('cpbms', 1);
});

test('copy-pasted NIK with spaces or apostrophe is still detected as duplicate', function () {
    foreach (['3274 0111 2233 0001', "'3274011122330001", '3274-0111-2233-0001'] as $pastedNik) {
        $this->actingAs($this->admin)
            ->from(route('cpbm.index'))
            ->post(route('cpbm.store'), [
                'nik' => $pastedNik,
                'name' => 'Hasil Copas',
                'address' => 'Karya Bakti',
                'district_id' => $this->district->id,
                'region_id' => $this->village->id,
            ])
            ->assertSessionHasErrors('nik');
    }

    $this->assertDatabaseCount('cpbms', 1);
});

test('manual input with a new NIK still saves, normalized', function () {
    $this->actingAs($this->admin)
        ->post(route('cpbm.store'), [
            'nik' => '3274 0111 2233 0002',
            'name' => '  Warga Baru  ',
            'address' => 'Jl. Baru',
            'district_id' => $this->district->id,
            'region_id' => $this->village->id,
        ])
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('cpbms', [
        'nik' => '3274011122330002',
        'name' => 'Warga Baru',
    ]);
});
