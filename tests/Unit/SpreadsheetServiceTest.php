<?php

use App\Services\SpreadsheetService;
use Illuminate\Http\UploadedFile;

test('spreadsheet service builds valid xlsx and reads it back accurately', function () {
    $service = new SpreadsheetService();

    $binary = $service->buildXlsx([
        [
            'name' => 'Data CPBM',
            'rows' => [
                ['nik', 'nama', 'alamat', 'rt', 'rw', 'kelurahan'],
                ['3274011234560001', 'Ahmad Subagja', 'Jl. Siliwangi No. 12', '001', '003', 'KESENDEN'],
                ['3274011234560002', 'Siti Aminah', 'Jl. Kartini No. 5', '002', '004', 'SUKAPURA'],
            ],
            'textColumns' => [0, 3, 4],
        ],
        [
            'name' => 'Referensi Wilayah',
            'rows' => [
                ['Kode', 'Kelurahan'],
                ['32.74.01.1003', 'KESENDEN'],
            ],
        ],
    ]);

    expect(substr($binary, 0, 4))->toBe("PK\x03\x04");

    $tempPath = tempnam(sys_get_temp_dir(), 'test_cpbm_') . '.xlsx';
    file_put_contents($tempPath, $binary);

    try {
        $uploaded = new UploadedFile(
            $tempPath,
            'cpbm.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $rows = $service->readRows($uploaded);

        expect($rows)->toHaveCount(3);
        expect($rows[0])->toBe(['nik', 'nama', 'alamat', 'rt', 'rw', 'kelurahan']);
        expect($rows[1][0])->toBe('3274011234560001');
        expect($rows[1][3])->toBe('001');
        expect($rows[2][1])->toBe('Siti Aminah');
    } finally {
        @unlink($tempPath);
    }
});

test('spreadsheet service reads csv with semicolon delimiter and utf8 bom', function () {
    $service = new SpreadsheetService();

    $csvContent = "\xEF\xBB\xBFnik;nama;alamat;kelurahan\n'3274019988770001;Budi Santoso;Jl. Pemuda No. 8;KESENDEN\n";
    $tempPath = tempnam(sys_get_temp_dir(), 'test_cpbm_csv_') . '.csv';
    file_put_contents($tempPath, $csvContent);

    try {
        $uploaded = new UploadedFile($tempPath, 'cpbm.csv', 'text/csv', null, true);
        $rows = $service->readRows($uploaded);

        expect($rows)->toHaveCount(2);
        expect($rows[0])->toBe(['nik', 'nama', 'alamat', 'kelurahan']);
        expect($rows[1])->toBe(["'3274019988770001", 'Budi Santoso', 'Jl. Pemuda No. 8', 'KESENDEN']);
    } finally {
        @unlink($tempPath);
    }
});
