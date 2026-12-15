<?php

use App\Models\Cpbm;
use App\Models\Region;
use App\Services\CpbmDuplicateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->admin = createAdminUser('admin-cpbm-duplicate@cirebon-rtlh.test', 'Admin Duplicate');

    $this->district = Region::firstOrCreate(
        ['code' => '32.74.03'],
        ['name' => 'Kesambi', 'type' => 'district', 'level' => 1, 'is_active' => true]
    );
    $this->village = Region::firstOrCreate(
        ['code' => '32.74.03.1001'],
        ['name' => 'KARYAMULYA', 'type' => 'village', 'level' => 2, 'parent_id' => $this->district->id, 'is_active' => true]
    );
});

test('detects near-duplicate CPBM from different sheets', function () {
    Cpbm::create([
        'nik' => '3274011122330001',
        'name' => 'Budi Santoso',
        'address' => 'Karya Bakti RT 01 RW 10',
        'rt' => '001',
        'rw' => '010',
        'region_id' => $this->village->id,
        'district_id' => $this->district->id,
        'phone' => '081234567890',
    ]);
    // Same warga from another sheet: NIK typo, name spelling variant.
    Cpbm::create([
        'nik' => '3274011122330007',
        'name' => 'Budi Santosa',
        'address' => 'Karya Bakti RT 01 RW 10',
        'rt' => '001',
        'rw' => '010',
        'region_id' => $this->village->id,
        'district_id' => $this->district->id,
    ]);
    // Unrelated warga must not be paired.
    Cpbm::create([
        'nik' => '3274019988776655',
        'name' => 'Siti Rahayu',
        'address' => 'Jl. Lain Sekali No. 99',
        'region_id' => $this->village->id,
    ]);

    $pairs = app(CpbmDuplicateService::class)->findCandidates();

    expect($pairs)->toHaveCount(1);
    expect($pairs[0]['score'])->toBeGreaterThanOrEqual(55);
    expect(implode(' ', $pairs[0]['reasons']))->toContain('NIK beda 1 digit');
});

test('admin can merge duplicate and ignore false pairs', function () {
    $keep = Cpbm::create([
        'nik' => '3274011122330001',
        'name' => 'Budi Santoso',
        'address' => 'Karya Bakti RT 01 RW 10',
        'rt' => '001',
        'rw' => '010',
        'region_id' => $this->village->id,
    ]);
    $drop = Cpbm::create([
        'nik' => '3274011122330007',
        'name' => 'Budi Santosa',
        'address' => 'Karya Bakti RT 01 RW 10',
        'rt' => '001',
        'rw' => '010',
        'region_id' => $this->village->id,
        'phone' => '081234567890',
    ]);

    $this->actingAs($this->admin)
        ->get(route('cpbm.duplicates'))
        ->assertOk()
        ->assertSee('Budi Santoso')
        ->assertSee('Budi Santosa');

    $this->actingAs($this->admin)
        ->post(route('cpbm.duplicates.merge'), [
            'keep_id' => $keep->id,
            'drop_id' => $drop->id,
        ])
        ->assertRedirect(route('cpbm.duplicates'));

    // Empty fields filled from the dropped row, duplicate deleted.
    $this->assertDatabaseHas('cpbms', [
        'id' => $keep->id,
        'phone' => '081234567890',
    ]);
    $this->assertDatabaseMissing('cpbms', ['id' => $drop->id]);

    // Ignored pairs stop being reported.
    $a = Cpbm::create(['nik' => '3274011122330011', 'name' => 'Agus Wijaya', 'address' => 'Jl. Sama', 'region_id' => $this->village->id, 'phone' => '089999999999']);
    $b = Cpbm::create(['nik' => '3274011122330012', 'name' => 'Agus Wijaya', 'address' => 'Jl. Sama', 'region_id' => $this->village->id, 'phone' => '089999999999']);

    expect(app(CpbmDuplicateService::class)->findCandidates())->not->toBeEmpty();

    $this->actingAs($this->admin)
        ->post(route('cpbm.duplicates.ignore'), ['a_id' => $a->id, 'b_id' => $b->id])
        ->assertRedirect(route('cpbm.duplicates'));

    $remaining = collect(app(CpbmDuplicateService::class)->findCandidates())
        ->filter(fn ($pair) => in_array($a->id, [$pair['a']->id, $pair['b']->id], true));
    expect($remaining)->toBeEmpty();
});
