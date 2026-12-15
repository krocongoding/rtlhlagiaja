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
    /**
     * Header names accepted for each field, after normalization (lowercase,
     * non-alphanumerics become underscores). Real CPBM lists from kelurahan /
     * dinas rarely use the template wording, so common variants are included:
     * "Nama CPBM", "NIK Kepala Keluarga", "Nama Kelurahan", "RT/RW", ...
     */
    private const HEADER_ALIASES = [
        'nik' => ['nik', 'no_ktp', 'ktp', 'nomor_induk_kependudukan', 'nik_kepala_keluarga', 'nik_kk', 'nik_cpbm', 'nik_penerima', 'no_nik', 'nomor_nik', 'nomor_ktp', 'no_ktp_kepala_keluarga'],
        'name' => ['nama', 'name', 'nama_lengkap', 'nama_kepala_keluarga', 'kepala_keluarga', 'nama_cpbm', 'nama_penerima', 'nama_penerima_bantuan', 'nama_kk', 'nama_kepala_kk', 'nama_warga', 'nama_pemilik_rumah', 'pemilik_rumah', 'nama_kepala_rumah_tangga', 'kepala_rumah_tangga'],
        'address' => ['alamat', 'address', 'alamat_lengkap', 'jalan', 'alamat_jalan', 'alamat_domisili', 'alamat_rumah', 'alamat_tempat_tinggal', 'domisili'],
        'rt' => ['rt'],
        'rw' => ['rw'],
        'rt_rw' => ['rt_rw', 'rtrw'],
        'village' => ['kelurahan', 'desa', 'kelurahan_desa', 'desa_kelurahan', 'nama_kelurahan', 'nama_desa', 'kel_desa', 'region', 'kode_kelurahan', 'wilayah'],
        'district' => ['kecamatan', 'district', 'nama_kecamatan'],
        'phone' => ['no_hp', 'telepon', 'no_telepon', 'no_telp', 'hp', 'wa', 'whatsapp', 'phone', 'nomor_hp', 'nomor_telepon', 'no_hp_wa', 'nomor_whatsapp', 'handphone', 'no_handphone', 'telp'],
        'latitude' => ['latitude', 'lat'],
        'longitude' => ['longitude', 'lng', 'lon', 'long'],
        'notes' => ['catatan', 'keterangan', 'notes', 'keterangan_tambahan'],
    ];

    /**
     * Columns that make a row look like a CPBM header. Used only to score
     * header candidates — none of them is individually required. A file is
     * importable as long as it identifies warga by name and/or NIK; whatever
     * else is present gets imported and the rest is completed manually.
     */
    private const SCORE_COLUMNS = [
        'nik' => 'NIK',
        'name' => 'Nama Kepala Keluarga',
        'address' => 'Alamat',
        'village' => 'Kelurahan',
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
        $sheets = $this->spreadsheet->readSheets($file);

        // Real CPBM files are not always template-shaped: data may sit below
        // title rows ("DAFTAR CALON PENERIMA ...", dinas name, year) and is
        // often split across several sheets (one tab per petugas/area, e.g.
        // RIFAN / RENDI / RAMOS / OPI). So find the header on EVERY sheet and
        // import all sheets that identify warga by name and/or NIK; rekap or
        // cover sheets without an identity column are skipped.
        $foundSheets = $this->findHeaders($sheets);

        if (empty($foundSheets)) {
            throw new RuntimeException(
                'Kolom nama atau NIK tidak ditemukan di file. '
                . 'Minimal file harus punya salah satu kolom identitas warga '
                . '(mis. "Nama CPBM", "Nama Kepala Keluarga", "NIK", atau "NIK/KTP"); '
                . 'kolom lain boleh tidak ada dan dilengkapi manual setelah import.'
            );
        }

        $dataRows = [];
        $allNiks = [];

        foreach ($foundSheets as $found) {
            $rawRows = $found['rows'];
            for ($i = $found['header_row_index'] + 1; $i < count($rawRows); $i++) {
                $rawRow = $rawRows[$i];
                if ($this->isRowEmpty($rawRow) || $this->isSkippableRow($rawRow)) {
                    continue;
                }

                $extracted = $this->extractRow($rawRow, $found['header_map']);
                $extracted['row_number'] = $i + 1;
                $extracted['sheet_name'] = $found['sheet_name'];
                $dataRows[] = $extracted;

                if ($extracted['nik'] !== '') {
                    $allNiks[] = $extracted['nik'];
                }
            }
        }

        if (empty($dataRows)) {
            throw new RuntimeException('Tidak ada baris data warga di bawah baris header.');
        }

        // Drop rekap rows that slipped in: the "name" is just a kecamatan or
        // kelurahan name with no NIK and no address — not a warga.
        $regionNames = Region::query()->pluck('name')
            ->map(fn ($n) => $this->normalizeRegionName((string) $n, ['kecamatan', 'kec', 'kelurahan', 'kel', 'desa']))
            ->filter()->unique()->all();
        $dataRows = array_values(array_filter($dataRows, function (array $row) use ($regionNames) {
            if ($row['nik'] !== '' || $row['address'] !== '' || $row['name'] === '') {
                return true;
            }
            $normalizedName = $this->normalizeRegionName($row['name'], ['kecamatan', 'kec', 'kelurahan', 'kel', 'desa']);

            return ! in_array($normalizedName, $regionNames, true);
        }));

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

                $existing = ! empty($payload['nik']) ? Cpbm::where('nik', $payload['nik'])->first() : null;

                if ($existing) {
                    if ($duplicateMode === 'skip') {
                        $skipped++;
                        continue;
                    }

                    // Partial import must not erase data that already exists:
                    // only fields actually present in the file overwrite.
                    $existing->update([
                        'name' => $payload['name'] !== '(Belum ada nama)' ? $payload['name'] : $existing->name,
                        'address' => $payload['address'] ?? $existing->address,
                        'rt' => $payload['rt'] ?? $existing->rt,
                        'rw' => $payload['rw'] ?? $existing->rw,
                        'district_id' => $payload['district_id'] ?? $existing->district_id,
                        'region_id' => $payload['region_id'] ?? $existing->region_id,
                        'phone' => $payload['phone'] ?? $existing->phone,
                        'latitude' => $payload['latitude'] ?? $existing->latitude,
                        'longitude' => $payload['longitude'] ?? $existing->longitude,
                        'notes' => $payload['notes'] ?? $existing->notes,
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
     * Find the sheet + row that holds the real header. Scores the first rows
     * of every sheet by how many required/known columns they map to, so title
     * rows and rekap sheets lose to the actual data table. A two-row header
     * (group label row above the column names) is tried as a merged candidate.
     *
     * @param  array<int, array{name: string, rows: array<int, array<int, string>>}>  $sheets
     * @return array{rows: array<int, array<int, string>>, header_row_index: int, header_map: array<string, int>}|null
     */
    /**
     * Best header candidate per sheet, keeping only sheets that identify
     * warga by name and/or NIK (data sheets), in workbook order.
     *
     * @return array<int, array{rows: array, header_row_index: int, header_map: array, sheet_name: string}>
     */
    private function findHeaders(array $sheets): array
    {
        $found = [];

        foreach ($sheets as $sheet) {
            $best = null;
            $bestScore = null;
            $rows = $sheet['rows'];
            $scanLimit = min(count($rows), 25);

            for ($i = 0; $i < $scanLimit; $i++) {
                if ($this->isRowEmpty($rows[$i])) {
                    continue;
                }

                $candidates = [
                    ['map' => $this->mapHeaders($rows[$i]), 'last_row' => $i],
                ];

                if ($i + 1 < count($rows) && ! $this->isRowEmpty($rows[$i + 1])) {
                    $merged = [];
                    $width = max(count($rows[$i]), count($rows[$i + 1]));
                    for ($c = 0; $c < $width; $c++) {
                        $merged[] = trim(($rows[$i][$c] ?? '') . ' ' . ($rows[$i + 1][$c] ?? ''));
                    }
                    $candidates[] = ['map' => $this->mapHeaders($merged), 'last_row' => $i + 1];
                }

                foreach ($candidates as $candidate) {
                    $requiredFound = count(array_intersect_key(self::SCORE_COLUMNS, $candidate['map']));
                    // [required columns, total known columns]; strictly greater
                    // wins, so ties keep the earliest sheet/row.
                    $score = [$requiredFound, count($candidate['map'])];

                    if ($bestScore === null || $score > $bestScore) {
                        $bestScore = $score;
                        $best = [
                            'rows' => $rows,
                            'header_row_index' => $candidate['last_row'],
                            'header_map' => $candidate['map'],
                            'sheet_name' => (string) ($sheet['name'] ?? ''),
                        ];
                    }
                }
            }

            // A data sheet identifies warga by NIK, or by name together with
            // at least one other known column. A lone "Nama" column is far
            // more likely a rekap (nama kecamatan/petugas + jumlah) than a
            // warga list, and importing it creates junk CPBM rows.
            if ($best !== null
                && (array_key_exists('nik', $best['header_map'])
                    || (array_key_exists('name', $best['header_map']) && count($best['header_map']) >= 2))) {
                $found[] = $best;
            }
        }

        return $found;
    }

    /**
     * Rows inside the data area that are not warga data: a repeated header row
     * (common when lists are pasted per kelurahan) or a total/footer row.
     *
     * @param  array<int, string>  $row
     */
    private function isSkippableRow(array $row): bool
    {
        $map = $this->mapHeaders($row);
        if (count(array_intersect_key(self::SCORE_COLUMNS, $map)) >= 3) {
            return true;
        }

        foreach ($row as $cell) {
            $normalized = $this->normalizeHeader((string) $cell);
            if ($normalized === '') {
                continue;
            }

            return in_array($normalized, ['total', 'jumlah', 'grand_total', 'rekap', 'subtotal'], true);
        }

        return false;
    }

    private function normalizeHeader(string $rawHeader): string
    {
        $normalized = strtolower(trim($rawHeader));
        // Drop parenthetical notes: "NIK (16 digit)" -> "nik"
        $normalized = preg_replace('/\([^)]*\)/', ' ', $normalized) ?? '';
        $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? '';
        $normalized = trim($normalized, '_');
        // Drop leading numbering: "1. NIK" -> "nik"
        $normalized = preg_replace('/^\d+_/', '', $normalized) ?? '';

        return $normalized;
    }

    /**
     * @param  array<int, string>  $headerRow
     * @return array<string, int>
     */
    private function mapHeaders(array $headerRow): array
    {
        $map = [];

        foreach ($headerRow as $colIndex => $rawHeader) {
            $normalized = $this->normalizeHeader((string) $rawHeader);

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

        // Fuzzy fallback for headers no alias list predicted, e.g. "NIK/KTP",
        // "No. KTP-el", "Nama Warga Penerima", "Kelurahan/Desa Domisili".
        // Exact matches above win first, so "Nama Kelurahan" stays village.
        $fuzzyRules = [
            'nik' => ['nik', 'ktp'],
            'village' => ['kelurahan', 'desa'],
            'district' => ['kecamatan'],
            'rt_rw' => ['rt_rw'],
            'name' => ['nama'],
            'address' => ['alamat'],
            'phone' => ['telepon', 'handphone', 'whatsapp', 'no_hp', 'nomor_hp'],
            'notes' => ['catatan', 'keterangan'],
        ];

        foreach ($headerRow as $colIndex => $rawHeader) {
            if (in_array($colIndex, $map, true)) {
                continue;
            }

            $normalized = $this->normalizeHeader((string) $rawHeader);
            if ($normalized === '') {
                continue;
            }
            $tokens = explode('_', $normalized);

            foreach ($fuzzyRules as $canonical => $needles) {
                if (array_key_exists($canonical, $map)) {
                    continue;
                }
                if ($canonical === 'name'
                    && array_intersect($tokens, ['kecamatan', 'kelurahan', 'desa', 'wilayah', 'petugas', 'surveyor', 'pendata', 'koordinator']) !== []) {
                    continue;
                }
                foreach ($needles as $needle) {
                    if (in_array($needle, $tokens, true) || str_contains($normalized, $needle)) {
                        $map[$canonical] = $colIndex;
                        break 2;
                    }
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

        $rt = $this->cleanTextNumeric($get('rt'));
        $rw = $this->cleanTextNumeric($get('rw'));

        // Combined "RT/RW" column, e.g. "003/005" or "3 - 5".
        if (($rt === '' || $rw === '') && $get('rt_rw') !== '') {
            $parts = preg_split('#[/\-]#', $get('rt_rw')) ?: [];
            $rt = $rt !== '' ? $rt : $this->cleanTextNumeric(trim($parts[0] ?? ''));
            $rw = $rw !== '' ? $rw : $this->cleanTextNumeric(trim($parts[1] ?? ''));
        }

        // RT/RW often only exists inside the address text, e.g.
        // "KARYA BAKTI RT 01 RW10 KARYAMULYA KESAMBI, Kota Cirebon".
        if (($rt === '' || $rw === '') && preg_match('/\bRT\.?\s*(\d{1,3})\s*\/?\s*RW\.?\s*(\d{1,3})\b/i', $get('address'), $m)) {
            $rt = $rt !== '' ? $rt : str_pad($m[1], 3, '0', STR_PAD_LEFT);
            $rw = $rw !== '' ? $rw : str_pad($m[2], 3, '0', STR_PAD_LEFT);
        }

        return [
            'nik' => $this->cleanTextNumeric($get('nik')),
            'raw_nik' => $get('nik'),
            'name' => $get('name'),
            'address' => $get('address'),
            'rt' => $rt,
            'rw' => $rw,
            'district' => $get('district'),
            'village' => $get('village'),
            'phone' => preg_replace('/[\s\-]+/', '', $this->cleanTextNumeric($get('phone'))) ?? '',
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
        // Partial import: missing/invalid optional data never blocks the row.
        // It is imported with what exists and flagged for manual completion.
        $incomplete = [];

        $nik = preg_replace('/[\s\-]+/', '', $row['nik']) ?? '';
        $nikValid = true;
        if ($nik === '') {
            $nikValid = false;
            $incomplete[] = 'NIK belum ada';
        } elseif (preg_match('/[eE]\+/', $row['raw_nik'])) {
            $nikValid = false;
            $incomplete[] = "NIK terformat notasi ilmiah Excel ({$row['raw_nik']}), isi ulang manual";
        } elseif (! preg_match('/^[0-9A-Za-z]{6,20}$/', $nik)) {
            $nikValid = false;
            $incomplete[] = "format NIK '{$nik}' tidak valid, isi ulang manual";
        }
        $storedNik = $nikValid ? $nik : null;

        $name = $row['name'];
        if ($name === '' && ! $nikValid) {
            $errors[] = 'Baris tidak punya nama maupun NIK yang valid, tidak bisa diimport.';
        } elseif ($name === '') {
            $name = '(Belum ada nama)';
            $incomplete[] = 'nama belum ada';
        }
        if (mb_strlen($name) > 255) {
            $name = mb_substr($name, 0, 255);
        }

        $address = $row['address'];
        if ($address === '') {
            $incomplete[] = 'alamat belum ada';
        } elseif (mb_strlen($address) > 500) {
            $address = mb_substr($address, 0, 500);
        }

        $rt = mb_substr($row['rt'], 0, 10);
        $rw = mb_substr($row['rw'], 0, 10);
        $phone = mb_substr($row['phone'], 0, 30);
        $notes = mb_substr($row['notes'], 0, 1000);

        // Resolve district & village in Kota Cirebon (optional)
        $matchedDistrict = $this->resolveDistrict($row['district'], $districts);
        if ($row['district'] !== '' && ! $matchedDistrict) {
            $incomplete[] = "kecamatan '{$row['district']}' tidak dikenali";
        }

        $matchedVillage = $this->resolveVillage($row['village'], $villages, $matchedDistrict?->id);
        if ($row['village'] === '') {
            $incomplete[] = 'kelurahan belum ada';
        } elseif (! $matchedVillage) {
            $incomplete[] = "kelurahan '{$row['village']}' tidak dikenali";
        } elseif ($matchedDistrict && $matchedVillage->parent_id && $matchedVillage->parent_id !== $matchedDistrict->id) {
            $incomplete[] = "kelurahan '{$matchedVillage->name}' tidak berada di Kecamatan '{$matchedDistrict->name}', kecamatan mengikuti kelurahan";
            $matchedDistrict = null;
        }

        // Optional coordinates: invalid ones are dropped, not fatal.
        $lat = null;
        $lng = null;
        if ($row['latitude'] !== '' && $row['longitude'] !== '') {
            if (is_numeric($row['latitude']) && is_numeric($row['longitude'])) {
                $lat = (float) $row['latitude'];
                $lng = (float) $row['longitude'];
                if ($lat < -6.7500 || $lat > -6.6900 || $lng < 108.5350 || $lng > 108.5800) {
                    $lat = $lng = null;
                    $incomplete[] = 'koordinat di luar Kota Cirebon, diabaikan';
                }
            } else {
                $incomplete[] = 'koordinat bukan angka, diabaikan';
            }
        } elseif ($row['latitude'] !== '' || $row['longitude'] !== '') {
            $incomplete[] = 'koordinat tidak berpasangan, diabaikan';
        }

        // Detect duplicate NIK within the same file
        if ($storedNik !== null && isset($seenNiksInFile[$storedNik])) {
            $errors[] = "NIK duplikat dengan {$seenNiksInFile[$storedNik]} di dalam file yang sama.";
        } elseif ($storedNik !== null) {
            $seenNiksInFile[$storedNik] = trim(($row['sheet_name'] ?? '') . ' baris ' . $row['row_number']);
        }

        $existing = $storedNik !== null ? $existingByNik->get($storedNik) : null;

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

        if ($status !== 'error' && ! empty($incomplete)) {
            $message .= ' Perlu dilengkapi manual: ' . implode('; ', $incomplete) . '.';
        }

        $districtId = $matchedVillage?->parent_id ?? $matchedDistrict?->id;

        return [
            'row_number' => $row['row_number'],
            'sheet_name' => $row['sheet_name'] ?? '',
            'nik' => $nik,
            'name' => $name,
            'address' => $address,
            'rt' => $rt !== '' ? $rt : null,
            'rw' => $rw !== '' ? $rw : null,
            'district_name' => $matchedVillage?->parent?->name ?? $matchedDistrict?->name ?? ($row['district'] ?: '-'),
            'village_name' => $matchedVillage?->name ?? ($row['village'] ?: '-'),
            'phone' => $phone !== '' ? $phone : null,
            'latitude' => $lat,
            'longitude' => $lng,
            'status' => $status,
            'message' => $message,
            'errors' => $errors,
            'incomplete' => $incomplete,
            'payload' => empty($errors) ? [
                'nik' => $storedNik,
                'name' => $name,
                'address' => $address !== '' ? $address : null,
                'rt' => $rt !== '' ? $rt : null,
                'rw' => $rw !== '' ? $rw : null,
                'district_id' => $districtId,
                'region_id' => $matchedVillage?->id,
                'phone' => $phone !== '' ? $phone : null,
                'latitude' => $lat,
                'longitude' => $lng,
                'notes' => $notes !== '' ? $notes : null,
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
