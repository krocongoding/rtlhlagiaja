<?php

use App\Models\House;
use App\Models\HouseCeiling;
use App\Models\HouseFloor;
use App\Models\HouseRoof;
use App\Models\HouseSanitation;
use App\Models\HouseStructure;
use App\Models\HouseUtility;
use App\Models\HouseWall;
use App\Models\MasterValue;
use App\Services\SpreadsheetService;

test('public csv and excel downloads export human-readable labels for published houses', function () {
    $village = getTestVillage('32.74.01.1002', 'Sukapura');

    $rbId = MasterValue::where('code', 'RB')->value('id');
    $cementId = MasterValue::where('code', 'CEMENT')->value('id');
    $brickId = MasterValue::where('code', 'BRICK')->value('id');
    $tileRoofId = MasterValue::where('code', 'TILE')->whereHas('category', fn ($q) => $q->where('code', 'ROOF_MATERIAL'))->value('id');
    $pdamId = MasterValue::where('code', 'PDAM')->value('id');
    $plnId = MasterValue::where('code', 'PLN')->value('id');

    $house = House::create([
        'house_code' => 'RTLH-DL-TEST-0001',
        'region_id' => $village->id,
        'area_m2' => 45.50,
        'occupant_count' => 4,
        'household_count' => 1,
        'survey_year' => 2026,
        'status' => 'published',
        'is_public' => true,
        'realization_status' => 'not_realized',
    ]);

    HouseStructure::create([
        'house_id' => $house->id,
        'foundation' => 'BATU KALI / BATU BELAH',
        'sloof_condition_id' => $rbId,
        'column_condition_id' => $rbId,
        'beam_condition_id' => $rbId,
    ]);
    HouseFloor::create(['house_id' => $house->id, 'material_id' => $cementId, 'condition_id' => $rbId]);
    HouseWall::create(['house_id' => $house->id, 'material_id' => $brickId, 'condition_id' => $rbId]);
    HouseCeiling::create(['house_id' => $house->id, 'condition_id' => $rbId]);
    HouseRoof::create(['house_id' => $house->id, 'frame_condition_id' => $rbId, 'material_id' => $tileRoofId, 'condition_id' => $rbId]);
    HouseSanitation::create(['house_id' => $house->id, 'toilet_available' => true, 'water_source_id' => $pdamId]);
    HouseUtility::create(['house_id' => $house->id, 'lighting_source_id' => $plnId, 'light_opening' => 'Ada', 'ventilation' => 'Ada']);

    // 1. Test CSV download
    $csvResponse = $this->get(route('public.download.rtlh', ['search' => 'RTLH-DL-TEST-0001']));
    $csvResponse->assertOk();

    $csvContent = $csvResponse->streamedContent();
    expect($csvContent)->toStartWith("\xEF\xBB\xBF");
    expect($csvContent)->toContain('"Kode RTLH";Kecamatan;Kelurahan;"Tahun Survei"');
    expect($csvContent)->toContain('RTLH-DL-TEST-0001;Kejaksan;SUKAPURA;2026');
    expect($csvContent)->toContain('RUSAK BERAT');
    expect($csvContent)->toContain('PDAM');
    expect($csvContent)->toContain('PLN');

    // 2. Test Excel (.xlsx) download
    $excelResponse = $this->get(route('public.download.rtlh.excel', ['search' => 'RTLH-DL-TEST-0001']));
    $excelResponse->assertOk();

    $binary = $excelResponse->getContent();
    expect(substr($binary, 0, 4))->toBe("PK\x03\x04");

    $tmpPath = tempnam(sys_get_temp_dir(), 'rtlh_dl_') . '.xlsx';
    file_put_contents($tmpPath, $binary);

    try {
        $rows = app(SpreadsheetService::class)->readXlsx($tmpPath);
        expect($rows)->toHaveCount(2);
        expect($rows[0][1])->toBe('Kode RTLH');
        expect($rows[1][1])->toBe('RTLH-DL-TEST-0001');
        expect($rows[1][2])->toBe('Kejaksan');
        expect($rows[1][3])->toBe('SUKAPURA');
        expect($rows[1][17])->toBe('RUSAK BERAT');
    } finally {
        @unlink($tmpPath);
    }
});
