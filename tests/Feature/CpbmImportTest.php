<?php

use App\Models\Cpbm;
use App\Models\Import;
use App\Models\Region;
use App\Services\SpreadsheetService;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->admin = createAdminUser('admin-cpbm-import@cirebon-rtlh.test', 'Admin Import');
    $this->surveyor = createSurveyorUser('surveyor-cpbm-import@cirebon-rtlh.test', 'Surveyor Import');

    $this->district = Region::firstOrCreate(
        ['code' => '32.74.01'],
        ['name' => 'Kejaksan', 'type' => 'district', 'level' => 1, 'is_active' => true]
    );

    $this->villageKesenden = Region::firstOrCreate(
        ['code' => '32.74.01.1003'],
        ['name' => 'KESENDEN', 'type' => 'village', 'level' => 2, 'parent_id' => $this->district->id, 'is_active' => true]
    );

    $this->villageSukapura = Region::firstOrCreate(
        ['code' => '32.74.01.1002'],
        ['name' => 'SUKAPURA', 'type' => 'village', 'level' => 2, 'parent_id' => $this->district->id, 'is_active' => true]
    );
});

test('admin and surveyor can access cpbm import page and download excel/csv templates', function () {
    $this->actingAs($this->admin)
        ->get(route('cpbm.import'))
        ->assertOk()
        ->assertSee('Import Data Calon Penerima Bantuan (CPBM)');

    $this->actingAs($this->surveyor)
        ->get(route('cpbm.import'))
        ->assertOk();

    $excelRes = $this->actingAs($this->surveyor)
        ->get(route('cpbm.template.excel'));
    $excelRes->assertOk();
    expect($excelRes->headers->get('content-type'))
        ->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect(substr($excelRes->getContent(), 0, 4))->toBe("PK\x03\x04");

    $csvRes = $this->actingAs($this->surveyor)
        ->get(route('cpbm.template.csv'));
    $csvRes->assertOk();

    $this->app['auth']->forgetGuards();
    $this->get(route('cpbm.import'))->assertRedirect(route('login'));
});

test('surveyor can preview and import multiple cpbm rows from xlsx and update duplicate nik', function () {
    // Existing CPBM that should be updated in default 'update' mode
    $existing = Cpbm::create([
        'nik' => '3274011122330001',
        'name' => 'Nama Lama',
        'address' => 'Alamat Lama',
        'region_id' => $this->villageKesenden->id,
        'district_id' => $this->district->id,
        'created_by' => $this->admin->id,
    ]);

    $spreadsheet = app(SpreadsheetService::class);
    $xlsxBinary = $spreadsheet->buildXlsx([
        [
            'name' => 'Data CPBM',
            'rows' => [
                ['nik', 'nama', 'alamat', 'rt', 'rw', 'kecamatan', 'kelurahan', 'no_hp', 'latitude', 'longitude', 'catatan'],
                ['3274011122330001', 'Nama Diperbarui', 'Jl. Baru No. 9', '002', '005', 'Kejaksan', 'Kel. Sukapura', '081299998888', '-6.710000', '108.550000', 'Update via Excel'],
                ['3274011122330002', 'Warga Baru Excel', 'Jl. Siliwangi No. 20', '001', '001', '', 'KESENDEN', '085211112222', '', '', 'Baru'],
                ['3274011122330003', 'Warga Kelurahan Salah', 'Jl. Contoh', '001', '001', '', 'KELURAHAN FIKTIF', '', '', '', ''],
            ],
            'textColumns' => [0, 3, 4, 7],
        ],
    ]);

    $tempPath = tempnam(sys_get_temp_dir(), 'cpbm_import_') . '.xlsx';
    file_put_contents($tempPath, $xlsxBinary);

    try {
        $file = new UploadedFile(
            $tempPath,
            'data_cpbm.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $previewRes = $this->actingAs($this->surveyor)
            ->post(route('cpbm.import.preview'), [
                'excel_file' => $file,
                'duplicate_mode' => 'update',
            ]);

        $previewRes->assertRedirect(route('cpbm.import'));

        $preview = session('cpbm_import_preview');
        expect($preview)->not->toBeNull();
        expect($preview['summary']['total_rows'])->toBe(3);
        // Partial import: the unrecognized-kelurahan row is no longer an
        // error; it imports with region null for manual completion.
        expect($preview['summary']['create_count'])->toBe(2);
        expect($preview['summary']['update_count'])->toBe(1);
        expect($preview['summary']['error_count'])->toBe(0);
        expect($preview['summary']['ready_count'])->toBe(3);

        $commitRes = $this->actingAs($this->surveyor)
            ->post(route('cpbm.import.store'), [
                'preview_token' => $preview['token'],
            ]);

        $commitRes->assertRedirect(route('cpbm.index'))
            ->assertSessionHas('ok');

        // Existing NIK updated
        $existing->refresh();
        expect($existing->name)->toBe('Nama Diperbarui');
        expect($existing->address)->toBe('Jl. Baru No. 9');
        expect($existing->region_id)->toBe($this->villageSukapura->id);

        // New NIK inserted with auto-resolved district
        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274011122330002',
            'name' => 'Warga Baru Excel',
            'region_id' => $this->villageKesenden->id,
            'district_id' => $this->district->id,
            'created_by' => $this->surveyor->id,
        ]);

        // Unrecognized village row saved without region, completed manually
        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274011122330003',
            'name' => 'Warga Kelurahan Salah',
            'region_id' => null,
        ]);

        // Import history recorded
        $this->assertDatabaseHas('imports', [
            'user_id' => $this->surveyor->id,
            'file_name' => 'data_cpbm.xlsx',
            'total_rows' => 3,
            'success_rows' => 3,
            'failed_rows' => 0,
            'status' => 'completed',
        ]);
    } finally {
        @unlink($tempPath);
    }
});

test('import supports semicolon csv and skip duplicate mode', function () {
    Cpbm::create([
        'nik' => '3274015544330001',
        'name' => 'Tetap Nama Lama',
        'address' => 'Alamat Lama',
        'region_id' => $this->villageKesenden->id,
        'district_id' => $this->district->id,
    ]);

    $csv = "\xEF\xBB\xBFnik;nama;alamat;rt;rw;kelurahan\n"
        . "'3274015544330001;Nama Baru Diabaikan;Alamat Baru;01;02;KESENDEN\n"
        . "'3274015544330002;Warga CSV Baru;Jl. Merdeka No. 7;03;04;SUKAPURA\n";

    $tempPath = tempnam(sys_get_temp_dir(), 'cpbm_csv_') . '.csv';
    file_put_contents($tempPath, $csv);

    try {
        $file = new UploadedFile($tempPath, 'warga.csv', 'text/csv', null, true);

        $res = $this->actingAs($this->admin)
            ->post(route('cpbm.import.store'), [
                'excel_file' => $file,
                'duplicate_mode' => 'skip',
            ]);

        $res->assertRedirect(route('cpbm.index'))
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274015544330001',
            'name' => 'Tetap Nama Lama',
        ]);

        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274015544330002',
            'name' => 'Warga CSV Baru',
            'region_id' => $this->villageSukapura->id,
        ]);
    } finally {
        @unlink($tempPath);
    }
});

test('import accepts dinas-style excel: rekap sheet first, title rows, alias headers, combined rt/rw', function () {
    $spreadsheet = app(SpreadsheetService::class);
    $xlsxBinary = $spreadsheet->buildXlsx([
        [
            'name' => 'Rekap',
            'rows' => [
                ['REKAP CPBM RTLH'],
                ['Kecamatan', 'Kelurahan', 'Jumlah CPBM'],
                ['Kejaksan', 'KESENDEN', '2'],
            ],
        ],
        [
            'name' => 'Data CPBM',
            'rows' => [
                ['DAFTAR CALON PENERIMA BANTUAN MANFAAT (CPBM) RTLH'],
                ['Dinas Perumahan Rakyat dan Kawasan Permukiman Kota Cirebon - Tahun 2026'],
                [''],
                ['No', 'NIK Kepala Keluarga', 'Nama CPBM', 'Alamat Domisili', 'RT/RW', 'Nama Kecamatan', 'Nama Kelurahan', 'No. HP/WA', 'Tahun Usulan'],
                ['1', '3274019988770001', 'Warga Format Dinas', 'Jl. Fiktif No. 1', '003/005', 'Kejaksan', 'KESENDEN', '081200001111', '2026'],
                ['2', '3274019988770002', 'Warga Kedua', 'Jl. Fiktif No. 2', '001/002', 'Kec. Kejaksan', 'Kel. Sukapura', '', '2026'],
                ['Jumlah', '', '2 CPBM', '', '', '', '', '', ''],
            ],
            'textColumns' => [1, 4, 7],
        ],
    ]);

    $tempPath = tempnam(sys_get_temp_dir(), 'cpbm_dinas_') . '.xlsx';
    file_put_contents($tempPath, $xlsxBinary);

    try {
        $file = new UploadedFile(
            $tempPath,
            'daftar_cpbm_dinas.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $res = $this->actingAs($this->admin)
            ->post(route('cpbm.import.store'), [
                'excel_file' => $file,
                'duplicate_mode' => 'update',
            ]);

        $res->assertRedirect(route('cpbm.index'))
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274019988770001',
            'name' => 'Warga Format Dinas',
            'rt' => '003',
            'rw' => '005',
            'region_id' => $this->villageKesenden->id,
            'district_id' => $this->district->id,
        ]);

        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274019988770002',
            'name' => 'Warga Kedua',
            'rt' => '001',
            'rw' => '002',
            'region_id' => $this->villageSukapura->id,
        ]);
    } finally {
        @unlink($tempPath);
    }
});

test('import is partial: NIK/KTP header, no kelurahan column, RT/RW inside address', function () {
    // Mirrors a real kelurahan list: identity + address only, header wording
    // is "NIK/KTP", and RT/RW exists only inside the address text.
    $spreadsheet = app(\App\Services\SpreadsheetService::class);
    $xlsx = $spreadsheet->buildXlsx([
        [
            'name' => 'Data',
            'rows' => [
                ['No', 'Nama Warga', 'NIK/KTP', 'Alamat'],
                [4, 'Warga Sebagian', '3274011122330004', 'KARYA BAKTI RT 01 RW10 KARYAMULYA KESAMBI, Kota Cirebon'],
                [5, 'Warga Tanpa Nik', '', 'Jl. Fiktif Saja'],
            ],
        ],
    ]);

    $tempPath = tempnam(sys_get_temp_dir(), 'cpbm_partial_') . '.xlsx';
    file_put_contents($tempPath, $xlsx);

    try {
        $file = new \Illuminate\Http\UploadedFile($tempPath, 'daftar-sebagian.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $res = $this->actingAs($this->admin)
            ->post(route('cpbm.import.store'), [
                'excel_file' => $file,
                'duplicate_mode' => 'update',
            ]);

        $res->assertRedirect(route('cpbm.index'))
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('cpbms', [
            'nik' => '3274011122330004',
            'name' => 'Warga Sebagian',
            'rt' => '001',
            'rw' => '010',
            'region_id' => null,
        ]);

        // Row without NIK still imports by name; NIK completed manually later.
        $this->assertDatabaseHas('cpbms', [
            'nik' => null,
            'name' => 'Warga Tanpa Nik',
            'region_id' => null,
        ]);
    } finally {
        @unlink($tempPath);
    }
});

test('import reads every data sheet in the workbook, skipping rekap sheets', function () {
    // One tab per petugas (RIFAN / RENDI / ...), plus a rekap tab with no
    // identity column that must not be imported as warga.
    $spreadsheet = app(\App\Services\SpreadsheetService::class);
    $xlsx = $spreadsheet->buildXlsx([
        [
            'name' => 'REKAP',
            'rows' => [
                ['Kecamatan', 'Kelurahan', 'Jumlah'],
                ['Kesambi', 'Karyamulya', '3'],
            ],
        ],
        [
            'name' => 'RIFAN',
            'rows' => [
                ['No', 'Nama', 'NIK/KTP', 'Alamat'],
                [1, 'Warga Sheet Satu', '3274011122330011', 'KARYA BAKTI RT 01 RW10'],
                [2, 'Warga Sheet Satu B', '3274011122330012', 'Jl. Fiktif Satu'],
            ],
        ],
        [
            'name' => 'RENDI',
            'rows' => [
                ['DAFTAR CPBM WILAYAH RENDI'],
                ['Nama CPBM', 'NIK', 'Nama Kelurahan'],
                ['Warga Sheet Dua', '3274011122330013', 'KESENDEN'],
            ],
        ],
    ]);

    $tempPath = tempnam(sys_get_temp_dir(), 'cpbm_sheets_') . '.xlsx';
    file_put_contents($tempPath, $xlsx);

    try {
        $file = new \Illuminate\Http\UploadedFile($tempPath, 'daftar-multi-sheet.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $res = $this->actingAs($this->admin)
            ->post(route('cpbm.import.store'), [
                'excel_file' => $file,
                'duplicate_mode' => 'update',
            ]);

        $res->assertRedirect(route('cpbm.index'))
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('cpbms', ['nik' => '3274011122330011', 'name' => 'Warga Sheet Satu', 'rt' => '001', 'rw' => '010']);
        $this->assertDatabaseHas('cpbms', ['nik' => '3274011122330012', 'name' => 'Warga Sheet Satu B']);
        $this->assertDatabaseHas('cpbms', ['nik' => '3274011122330013', 'name' => 'Warga Sheet Dua', 'region_id' => $this->villageKesenden->id]);
        $this->assertDatabaseCount('cpbms', 3);
    } finally {
        @unlink($tempPath);
    }
});

test('import ignores hidden sheets and rekap sheets with kecamatan names', function () {
    $spreadsheet = app(\App\Services\SpreadsheetService::class);
    $xlsx = $spreadsheet->buildXlsx([
        [
            'name' => 'RIFAN',
            'rows' => [
                ['Nama', 'NIK/KTP', 'Alamat'],
                ['Warga Asli', '3274011122330021', 'Jl. Fiktif Asli'],
            ],
        ],
        [
            // Rekap per kecamatan: must not become warga rows.
            'name' => 'REKAP KECAMATAN',
            'rows' => [
                ['Nama Kecamatan', 'Nama Kelurahan', 'Jumlah'],
                ['Kejaksan', 'KESENDEN', '10'],
                ['Kesambi', 'Karyamulya', '7'],
            ],
        ],
        [
            // Will be marked hidden below: old/template data, not a visible tab.
            'name' => 'DATA LAMA',
            'rows' => [
                ['Nama', 'NIK', 'Alamat'],
                ['Warga Sheet Tersembunyi', '3274011122330099', 'Jl. Lama'],
            ],
        ],
    ]);

    $tempPath = tempnam(sys_get_temp_dir(), 'cpbm_hidden_') . '.xlsx';
    file_put_contents($tempPath, $xlsx);

    // Mark the DATA LAMA sheet as hidden in workbook.xml, like Excel does.
    $zip = new ZipArchive;
    $zip->open($tempPath);
    $workbookXml = $zip->getFromName('xl/workbook.xml');
    $workbookXml = str_replace('name="DATA LAMA"', 'name="DATA LAMA" state="hidden"', $workbookXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->close();

    try {
        $file = new \Illuminate\Http\UploadedFile($tempPath, 'daftar-hidden.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $res = $this->actingAs($this->admin)
            ->post(route('cpbm.import.store'), [
                'excel_file' => $file,
                'duplicate_mode' => 'update',
            ]);

        $res->assertRedirect(route('cpbm.index'))
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('cpbms', ['nik' => '3274011122330021', 'name' => 'Warga Asli']);
        $this->assertDatabaseMissing('cpbms', ['nik' => '3274011122330099']);
        $this->assertDatabaseMissing('cpbms', ['name' => 'Kejaksan']);
        $this->assertDatabaseMissing('cpbms', ['name' => 'Kesambi']);
        $this->assertDatabaseCount('cpbms', 1);
    } finally {
        @unlink($tempPath);
    }
});
