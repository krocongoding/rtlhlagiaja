<?php

namespace App\Services;

use App\Models\Cpbm;
use App\Models\Import;
use App\Models\Region;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CpbmImportService
{
    private const HEADER_ALIASES = [
        'nik' => ['nik', 'no_ktp', 'ktp', 'nomor_induk_kependudukan'],
        'name' => ['nama', 'name', 'nama_lengkap', 'nama_kepala_keluarga', 'kepala_keluarga'],
        'address' => ['alamat', 'address', 'alamat_lengkap', 'jalan', 'alamat_jalan'],
        'rt' => ['rt'],
        'rw' => ['rw'],
        'village' => ['kelurahan', 'desa', 'kelurahan_desa', 'region', 'kode_kelurahan', 'wilayah'],
        'district' => ['kecamatan', 'district'],
        'phone' => ['no_hp', 'telepon', 'no_telepon', 'no_telp', 'hp', 'wa', 'whatsapp', 'phone'],
        'latitude' => ['latitude', 'lat'],
        'longitude' => ['longitude', 'lng', 'lon', 'long'],
        'notes' => ['catatan', 'keterangan', 'notes'],
    ];

    public function __construct(private SpreadsheetService $spreadsheet) {}

    /**
     * Parse and validate uploaded spreadsheet rows before committing.
     *
     * @return array{
     *   duplicate_mode: string,
     *   file_name: string,
     *   file_type: string,
     *   summary: array{total_rows: int, create_count: int, update_count: int, skip_count: int, error_count: int, ready_count: int},
     *   rows: array<int, array<string, mixed>>
     * }
     */
    public function analyze(UploadedFile $file, string $duplicateMode = 'update'): array
    {
        $duplicateMode = in_array($duplicateMode, ['update', 'skip'], true) ? $duplicateMode : 'update';
        $rawRows = $this->spreadsheet->readRows($file);

        $headerRowIndex = null;
        $headerMap = [];

        foreach ($rawRows as $idx => $row) {
            if ($this->isRowEmpty($row)) {
                continue;
            }

            $headerRowIndex = $idx;
            $headerMap = $this->mapHeaders($row);
            break;
        }

        if ($headerRowIndex === null) {
            throw new RuntimeException('File tidak berisi data atau semua baris kosong.');
        }

        $requiredColumns = [
            'nik' => 'NIK',
            'name' => 'Nama Kepala Keluarga',
            'address' => 'Alamat',
            'village' => 'Kelurahan',
        ];

        $missingHeaders = [];
        foreach ($requiredColumns as $key => $label) {
            if (! array_key_exists($key, $headerMap)) {
                $missingHeaders[] = "{$label} ({$key})";
            }
        }

        if (! empty($missingHeaders)) {
            throw new RuntimeException(
                'Kolom wajib tidak ditemukan pada baris header: ' . implode(', ', $missingHeaders)
                . '. Pastikan menggunakan template CPBM resmi.'
            );
        }

        $dataRows = [];
        $allNiks = [];

        for ($i = $headerRowIndex + 1; $i < count($rawRows); $i++) {
            $rawRow = $rawRows[$i];
            if ($this->isRowEmpty($rawRow)) {
                continue;
            }

            $extracted = $this->extractRow($rawRow, $headerMap);
            $extracted['row_number'] = $i + 1;
            $dataRows[] = $extracted;

            if ($extracted['nik'] !== '') {
                $allNiks[] = $extracted['nik'];
            }
        }

        if (empty($dataRows)) {
            throw new RuntimeException('Tidak ada baris data warga di bawah baris header.');
        }

        $existingByNik = Cpbm::query()
            ->whereIn('nik', array_values(array_unique($allNiks)))
            ->get()
            ->keyBy('nik');

        $regions = $this->loadRegionLookups();

        $analyzedRows = [];
        $seenNiksInFile = [];
        $summary = [
            'total_rows' => count($dataRows),
            'create_count' => 0,
            'update_count' => 0,
            'skip_count' => 0,
            'error_count' => 0,
            'ready_count' => 0,
        ];

        foreach ($dataRows as $row) {
            $validated = $this->validateRow(
                $row,
                $regions['villages'],
                $regions['districts'],
                $existingByNik,
                $seenNiksInFile,
                $duplicateMode
            );

            $analyzedRows[] = $validated;

            match ($validated['status']) {
                'create' => $summary['create_count']++,
                'update' => $summary['update_count']++,
                'skip' => $summary['skip_count']++,
                default => $summary['error_count']++,
            };
        }

        $summary['ready_count'] = $summary['create_count'] + $summary['update_count'];

        return [
            'duplicate_mode' => $duplicateMode,
            'file_name' => $file->getClientOriginalName(),
            'file_type' => strtolower($file->getClientOriginalExtension() ?: 'xlsx'),
            'summary' => $summary,
            'rows' => $analyzedRows,
        ];
    }

    /**
     * Persist validated rows into `cpbms`, log into `imports` and `audit_logs`.
     *
     * @param  array<int, array<string, mixed>>  $analyzedRows
     * @return array{created: int, updated: int, skipped: int, failed: int, import_id: int}
     */
    public function commit(
        array $analyzedRows,
        User $user,
        string $fileName,
        string $fileType = 'xlsx',
        string $duplicateMode = 'update'
    ): array {
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $failed = 0;

        $importRecord = DB::transaction(function () use (
            $analyzedRows,
            $user,
            $fileName,
            $fileType,
            $duplicateMode,
            &$created,
            &$updated,
            &$skipped,
            &$failed
        ) {
            foreach ($analyzedRows as $row) {
                $status = $row['status'] ?? 'error';

                if ($status === 'error') {
                    $failed++;
                    continue;
                }

                if ($status === 'skip') {
                    $skipped++;
                    continue;
                }

                $payload = $row['payload'] ?? null;
                if (! is_array($payload)) {
                    $failed++;
                    continue;
                }

                $existing = Cpbm::where('nik', $payload['nik'])->first();

                if ($existing) {
                    if ($duplicateMode === 'skip') {
                        $skipped++;
                        continue;
                    }

                    $existing->update([
                        'name' => $payload['name'],
                        'address' => $payload['address'],
                        'rt' => $payload['rt'],
                        'rw' => $payload['rw'],
                        'district_id' => $payload['district_id'] ?? $existing->district_id,
                        'region_id' => $payload['region_id'],
                        'phone' => $payload['phone'],
                        'latitude' => $payload['latitude'],
                        'longitude' => $payload['longitude'],
                        'notes' => $payload['notes'],
                        'updated_by' => $user->id,
                    ]);
                    $updated++;
                } else {
                    Cpbm::create([
                        'nik' => $payload['nik'],
                        'name' => $payload['name'],
                        'address' => $payload['address'],
                        'rt' => $payload['rt'],
                        'rw' => $payload['rw'],
                        'district_id' => $payload['district_id'],
                        'region_id' => $payload['region_id'],
                        'phone' => $payload['phone'],
                        'latitude' => $payload['latitude'],
                        'longitude' => $payload['longitude'],
                        'notes' => $payload['notes'],
                        'created_by' => $user->id,
                        'updated_by' => $user->id,
                    ]);
                    $created++;
                }
            }

            $totalRows = count($analyzedRows);
            $successRows = $created + $updated;

            return Import::create([
                'user_id' => $user->id,
                'file_name' => mb_substr($fileName, 0, 255),
                'file_type' => mb_substr($fileType, 0, 30),
                'total_rows' => $totalRows,
                'success_rows' => $successRows,
                'failed_rows' => $failed,
                'status' => $successRows > 0 ? 'completed' : ($failed > 0 ? 'failed' : 'completed'),
            ]);
        });

        AuditLogger::log(
            $user,
            'IMPORT_CPBM',
            'Import',
            $importRecord->id,
            null,
            [
                'file_name' => $fileName,
                'file_type' => $fileType,
                'duplicate_mode' => $duplicateMode,
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
                'failed' => $failed,
            ]
        );

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'failed' => $failed,
            'import_id' => $importRecord->id,
        ];
    }

    /**
     * Build official .xlsx template bytes with Data CPBM + Referensi Wilayah sheets.
     */
    public function buildExcelTemplate(): string
    {
        $regions = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->with('parent')
            ->orderBy('code')
            ->get();

        $sampleVillage = $regions->first();
        $sampleDistrictName = $sampleVillage?->parent?->name ?? 'Kejaksan';
        $sampleVillageName = $sampleVillage?->name ?? 'KESENDEN';

        $dataRows = [
            ['nik', 'nama', 'alamat', 'rt', 'rw', 'kecamatan', 'kelurahan', 'no_hp', 'latitude', 'longitude', 'catatan'],
            ['3274011234560001', 'Bapak Ahmad Subagja', 'Jl. Siliwangi Gang Melati No. 12', '001', '003', $sampleDistrictName, $sampleVillageName, '081234567890', '-6.706500', '108.556200', 'Contoh baris (boleh dihapus/diganti)'],
            ['3274011234560002', 'Ibu Siti Aminah', 'Jl. Kartini Blok Cempaka No. 5', '002', '004', $sampleDistrictName, $sampleVillageName, '085298765432', '', '', 'Koordinat opsional'],
        ];

        $refRows = [
            ['Kode Kelurahan (BPS)', 'Nama Kelurahan', 'Nama Kecamatan', 'Keterangan'],
        ];

        foreach ($regions as $village) {
            $refRows[] = [
                $village->code,
                $village->name,
                $village->parent?->name ?? '-',
                'Wajib gunakan nama atau kode kelurahan ini',
            ];
        }

        return $this->spreadsheet->buildXlsx([
            [
                'name' => 'Data CPBM',
                'rows' => $dataRows,
                'textColumns' => [0, 3, 4, 7],
            ],
            [
                'name' => 'Referensi Wilayah',
                'rows' => $refRows,
                'textColumns' => [0],
            ],
        ]);
    }

    /**
     * @param  array<int, string>  $row
     */
    private function isRowEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $headerRow
     * @return array<string, int>
     */
    private function mapHeaders(array $headerRow): array
    {
        $map = [];

        foreach ($headerRow as $colIndex => $rawHeader) {
            $normalized = strtolower(trim((string) $rawHeader));
            $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? '';
            $normalized = trim($normalized, '_');

            if ($normalized === '') {
                continue;
            }

            foreach (self::HEADER_ALIASES as $canonical => $aliases) {
                if (in_array($normalized, $aliases, true) && ! array_key_exists($canonical, $map)) {
                    $map[$canonical] = $colIndex;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<string, int>  $headerMap
     * @return array<string, mixed>
     */
    private function extractRow(array $row, array $headerMap): array
    {
        $get = fn (string $key): string => isset($headerMap[$key]) ? trim((string) ($row[$headerMap[$key]] ?? '')) : '';

        return [
            'nik' => $this->cleanTextNumeric($get('nik')),
            'raw_nik' => $get('nik'),
            'name' => $get('name'),
            'address' => $get('address'),
            'rt' => $this->cleanTextNumeric($get('rt')),
            'rw' => $this->cleanTextNumeric($get('rw')),
            'district' => $get('district'),
            'village' => $get('village'),
            'phone' => $this->cleanTextNumeric($get('phone')),
            'latitude' => str_replace(',', '.', $get('latitude')),
            'longitude' => str_replace(',', '.', $get('longitude')),
            'notes' => $get('notes'),
        ];
    }

    private function cleanTextNumeric(string $value): string
    {
        $cleaned = trim($value);
        $cleaned = ltrim($cleaned, "'");

        return trim($cleaned);
    }

    /**
     * @return array{villages: Collection<int, Region>, districts: Collection<int, Region>}
     */
    private function loadRegionLookups(): array
    {
        $villages = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->with('parent')
            ->get();

        $districts = Region::kotaCirebon()
            ->whereIn('type', ['district', 'kecamatan'])
            ->where('is_active', true)
            ->get();

        return [
            'villages' => $villages,
            'districts' => $districts,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<int, Region>  $villages
     * @param  Collection<int, Region>  $districts
     * @param  Collection<string, Cpbm>  $existingByNik
     * @param  array<string, int>  $seenNiksInFile
     * @return array<string, mixed>
     */
    private function validateRow(
        array $row,
        Collection $villages,
        Collection $districts,
        Collection $existingByNik,
        array &$seenNiksInFile,
        string $duplicateMode
    ): array {
        $errors = [];

        $nik = preg_replace('/[\s\-]+/', '', $row['nik']) ?? '';
        if ($nik === '') {
            $errors[] = 'NIK wajib diisi.';
        } elseif (preg_match('/[eE]\+/', $row['raw_nik'])) {
            $errors[] = "NIK '{$row['raw_nik']}' terformat notasi ilmiah Excel; ubah format kolom NIK menjadi Text.";
        } elseif (mb_strlen($nik) > 20) {
            $errors[] = 'NIK maksimal 20 karakter.';
        } elseif (! preg_match('/^[0-9]{16}$/', $nik)) {
            if (! preg_match('/^[0-9A-Za-z]{6,20}$/', $nik)) {
                $errors[] = 'Format NIK tidak valid (harus 16 digit angka).';
            }
        }

        if ($row['name'] === '') {
            $errors[] = 'Nama Kepala Keluarga wajib diisi.';
        } elseif (mb_strlen($row['name']) > 255) {
            $errors[] = 'Nama maksimal 255 karakter.';
        }

        if ($row['address'] === '') {
            $errors[] = 'Alamat wajib diisi.';
        } elseif (mb_strlen($row['address']) > 500) {
            $errors[] = 'Alamat maksimal 500 karakter.';
        }

        if (mb_strlen($row['rt']) > 10) {
            $errors[] = 'RT maksimal 10 karakter.';
        }
        if (mb_strlen($row['rw']) > 10) {
            $errors[] = 'RW maksimal 10 karakter.';
        }
        if (mb_strlen($row['phone']) > 30) {
            $errors[] = 'Nomor HP/telepon maksimal 30 karakter.';
        }
        if (mb_strlen($row['notes']) > 1000) {
            $errors[] = 'Catatan maksimal 1000 karakter.';
        }

        // Resolve district & village in Kota Cirebon
        $matchedDistrict = $this->resolveDistrict($row['district'], $districts);
        if ($row['district'] !== '' && ! $matchedDistrict) {
            $errors[] = "Kecamatan '{$row['district']}' tidak ditemukan di Kota Cirebon.";
        }

        $matchedVillage = $this->resolveVillage($row['village'], $villages, $matchedDistrict?->id);
        if ($row['village'] === '') {
            $errors[] = 'Kelurahan wajib diisi.';
        } elseif (! $matchedVillage) {
            $errors[] = "Kelurahan '{$row['village']}' tidak ditemukan di Kota Cirebon.";
        } elseif ($matchedDistrict && $matchedVillage->parent_id && $matchedVillage->parent_id !== $matchedDistrict->id) {
            $errors[] = "Kelurahan '{$matchedVillage->name}' tidak berada di Kecamatan '{$matchedDistrict->name}'.";
        }

        // Validate optional coordinates (Kota Cirebon bounds matching CpbmRequest)
        $lat = null;
        $lng = null;
        $hasLat = $row['latitude'] !== '';
        $hasLng = $row['longitude'] !== '';

        if ($hasLat !== $hasLng) {
            $errors[] = 'Latitude dan Longitude harus diisi berpasangan.';
        } elseif ($hasLat && $hasLng) {
            if (! is_numeric($row['latitude']) || ! is_numeric($row['longitude'])) {
                $errors[] = 'Latitude dan Longitude harus berupa angka.';
            } else {
                $lat = (float) $row['latitude'];
                $lng = (float) $row['longitude'];

                if ($lat < -6.7500 || $lat > -6.6900 || $lng < 108.5350 || $lng > 108.5800) {
                    $errors[] = 'Koordinat berada di luar batas wilayah Kota Cirebon.';
                }
            }
        }

        // Detect duplicate NIK within the same file
        if ($nik !== '' && isset($seenNiksInFile[$nik])) {
            $errors[] = "NIK duplikat dengan baris {$seenNiksInFile[$nik]} di dalam file yang sama.";
        } elseif ($nik !== '') {
            $seenNiksInFile[$nik] = $row['row_number'];
        }

        $existing = $nik !== '' ? $existingByNik->get($nik) : null;

        if (! empty($errors)) {
            $status = 'error';
            $message = implode(' ', $errors);
        } elseif ($existing) {
            if ($duplicateMode === 'skip') {
                $status = 'skip';
                $message = "NIK sudah terdaftar ({$existing->name}) — akan dilewati.";
            } else {
                $status = 'update';
                $message = "NIK sudah terdaftar ({$existing->name}) — data akan diperbarui.";
            }
        } else {
            $status = 'create';
            $message = 'Siap ditambahkan sebagai CPBM baru.';
        }

        $districtId = $matchedVillage?->parent_id ?? $matchedDistrict?->id;

        return [
            'row_number' => $row['row_number'],
            'nik' => $nik,
            'name' => $row['name'],
            'address' => $row['address'],
            'rt' => $row['rt'] !== '' ? $row['rt'] : null,
            'rw' => $row['rw'] !== '' ? $row['rw'] : null,
            'district_name' => $matchedVillage?->parent?->name ?? $matchedDistrict?->name ?? ($row['district'] ?: '-'),
            'village_name' => $matchedVillage?->name ?? ($row['village'] ?: '-'),
            'phone' => $row['phone'] !== '' ? $row['phone'] : null,
            'latitude' => $lat,
            'longitude' => $lng,
            'status' => $status,
            'message' => $message,
            'errors' => $errors,
            'payload' => empty($errors) && $matchedVillage ? [
                'nik' => $nik,
                'name' => $row['name'],
                'address' => $row['address'],
                'rt' => $row['rt'] !== '' ? $row['rt'] : null,
                'rw' => $row['rw'] !== '' ? $row['rw'] : null,
                'district_id' => $districtId,
                'region_id' => $matchedVillage->id,
                'phone' => $row['phone'] !== '' ? $row['phone'] : null,
                'latitude' => $lat,
                'longitude' => $lng,
                'notes' => $row['notes'] !== '' ? $row['notes'] : null,
            ] : null,
        ];
    }

    /**
     * @param  Collection<int, Region>  $districts
     */
    private function resolveDistrict(string $input, Collection $districts): ?Region
    {
        $normalized = $this->normalizeRegionName($input, ['kecamatan', 'kec']);
        if ($normalized === '') {
            return null;
        }

        return $districts->first(function (Region $district) use ($input, $normalized) {
            return strcasecmp(trim($district->code), trim($input)) === 0
                || $this->normalizeRegionName($district->name, ['kecamatan', 'kec']) === $normalized;
        });
    }

    /**
     * @param  Collection<int, Region>  $villages
     */
    private function resolveVillage(string $input, Collection $villages, ?int $districtId = null): ?Region
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        $normalized = $this->normalizeRegionName($trimmed, ['kelurahan', 'kel', 'desa']);

        $candidates = $villages->filter(function (Region $village) use ($trimmed, $normalized) {
            return strcasecmp(trim($village->code), $trimmed) === 0
                || $this->normalizeRegionName($village->name, ['kelurahan', 'kel', 'desa']) === $normalized;
        });

        if ($districtId !== null && $candidates->count() > 1) {
            $scoped = $candidates->firstWhere('parent_id', $districtId);
            if ($scoped) {
                return $scoped;
            }
        }

        return $candidates->first();
    }

    /**
     * @param  array<int, string>  $prefixes
     */
    private function normalizeRegionName(string $name, array $prefixes): string
    {
        $clean = strtoupper(trim($name));
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';

        foreach ($prefixes as $prefix) {
            $pattern = '/^' . preg_quote(strtoupper($prefix), '/') . '\.?\s+/';
            $clean = preg_replace($pattern, '', $clean) ?? $clean;
        }

        return trim($clean);
    }
}
