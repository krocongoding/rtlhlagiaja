<?php

namespace Database\Seeders;

use App\Models\House;
use App\Models\HouseCeiling;
use App\Models\HouseFloor;
use App\Models\HouseOccupant;
use App\Models\HouseRoof;
use App\Models\HouseSanitation;
use App\Models\HouseStructure;
use App\Models\HouseUtility;
use App\Models\HouseWall;
use App\Models\MasterCategory;
use App\Models\Region;
use App\Models\User;
use App\Services\HouseAssessmentService;
use App\Services\HouseDataService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class Dummy100RtlhSeeder extends Seeder
{
    public function run(): void
    {
        $villages = Region::kotaCirebon()
            ->with('parent')
            ->where('is_active', true)
            ->where('level', 2)
            ->orderBy('id')
            ->get()
            ->values();

        if ($villages->isEmpty()) {
            $this->command->error('Data kelurahan Kota Cirebon tidak ditemukan. Jalankan RegionSeeder dan KotaCirebonRegionSeeder terlebih dahulu.');
            return;
        }

        $categories = MasterCategory::with('values')
            ->get()
            ->mapWithKeys(fn ($cat) => [
                $cat->code => $cat->values->pluck('id', 'code')->toArray(),
            ])
            ->toArray();

        $adminUser = User::whereHas('roles', fn ($q) => $q->where('slug', 'admin'))->first() ?? User::first();
        $surveyorUser = User::whereHas('roles', fn ($q) => $q->where('slug', 'surveyor'))->first() ?? $adminUser;

        if (! $adminUser) {
            $this->command->error('User Admin/Surveyor tidak ditemukan.');
            return;
        }

        $houseDataService = app(HouseDataService::class);
        $assessmentService = app(HouseAssessmentService::class);

        $firstNames = [
            'Ahmad', 'Asep', 'Bambang', 'Cecep', 'Dadan', 'Dedi', 'Eko', 'Endang', 'Fajar', 'Gunawan',
            'Hadi', 'Hendra', 'Heru', 'Irfan', 'Iwan', 'Jajang', 'Joko', 'Karsono', 'Kurnia', 'Lukman',
            'Maman', 'Nana', 'Nanang', 'Oman', 'Pardi', 'Rahmat', 'Rudi', 'Ruslan', 'Saiful', 'Slamet',
            'Sobari', 'Suherman', 'Sukardi', 'Sumardi', 'Supriadi', 'Surya', 'Taufik', 'Ujang', 'Wahyu', 'Yadi',
            'Yanto', 'Yusuf', 'Zainal', 'Aan', 'Agus', 'Budi', 'Candra', 'Didi', 'Entis', 'Firman',
            'Aminah', 'Ani', 'Asih', 'Atikah', 'Cicih', 'Dedeh', 'Dewi', 'Euis', 'Fatimah', 'Fitri',
            'Hartini', 'Henny', 'Ida', 'Iis', 'Imas', 'Indah', 'Irma', 'Kartini', 'Kokom', 'Laila',
            'Lestari', 'Lilis', 'Mardiah', 'Mimin', 'Nani', 'Nengsih', 'Nining', 'Novi', 'Nurhayati', 'Nurlaela',
            'Popon', 'Ratna', 'Rina', 'Rohimah', 'Rukmini', 'Sari', 'Siti', 'Sri', 'Suci', 'Sumiati',
            'Sunarti', 'Tati', 'Tini', 'Titin', 'Umi', 'Wati', 'Wiwin', 'Yanti', 'Yayah', 'Yulia',
        ];

        $lastNames = [
            'Saputra', 'Wijaya', 'Hidayat', 'Pratama', 'Kusuma', 'Nugroho', 'Santoso', 'Permana', 'Susanto', 'Maulana',
            'Setiawan', 'Ramadhan', 'Purnama', 'Suryana', 'Mulyana', 'Firmansyah', 'Kurniawan', 'Hakim', 'Fauzi', 'Gunadi',
            'Suharto', 'Handayani', 'Rahayu', 'Lestari', 'Astuti', 'Wulandari', 'Kartika', 'Puspita', 'Sari', 'Anggraini',
            'Ningsih', 'Rohmah', 'Khasanah', 'Mulyani', 'Utami', 'Widodo', 'Budiman', 'Hardiansyah', 'Iskandar', 'Zulkarnain',
        ];

        $streetNames = [
            'Jl. Kesambi Dalam', 'Gg. Empang', 'Jl. Kanggraksan', 'Jl. Penggung Raya', 'Jl. Kalijaga',
            'Jl. Pekalipan Selatan', 'Jl. Kebon Baru', 'Gg. Melati', 'Jl. Pulasaren', 'Jl. Drajat',
            'Jl. Pramuka', 'Jl. Karya Mulya', 'Jl. Perjuangan', 'Gg. Bhakti', 'Jl. Cipto Mangunkusumo',
            'Jl. Karang Jalak', 'Jl. Kesunean', 'Jl. Panjunan', 'Jl. Lemahwungkuk', 'Jl. Pegambiran',
            'Jl. Argasunya', 'Jl. Kecapi', 'Jl. Larangan', 'Jl. Sunyaragi', 'Jl. Pekiringan',
        ];

        $blocks = [
            'Blok A', 'Blok B', 'Blok C', 'Blok Kali', 'Blok Tengah',
            'Blok Kidul', 'Blok Lor', 'Blok Wetan', 'Blok Kulon', 'Blok Kebon',
        ];

        // Titik pusat perkiraan tiap kecamatan di Kota Cirebon (dalam batas -6.7500..-6.6900, 108.5350..108.5800)
        $districtCenters = [
            'Kejaksan' => [-6.7065, 108.5525],
            'Lemahwungkuk' => [-6.7215, 108.5715],
            'Harjamukti' => [-6.7410, 108.5555],
            'Pekalipan' => [-6.7225, 108.5605],
            'Kesambi' => [-6.7265, 108.5465],
        ];

        $foundations = [
            'BATU KALI / BATU BELAH',
            'BETON BERTULANG / TAPAK',
            'BATA MERAH / ROLAG',
            'KAYU / CERUCUK',
            'BAMBU',
            'TANPA PONDASI / MENUMPANG TANAH',
        ];

        $fundingSources = [
            'APBD Kota Cirebon',
            'APBD Provinsi Jawa Barat',
            'BSPS (Kementerian PKP / PUPR)',
            'BAZNAS Kota Cirebon',
            'CSR Perusahaan Daerah',
        ];

        $occupations = [
            'Buruh Harian Lepas', 'Pedagang Kaki Lima', 'Nelayan', 'Penjahit', 'Tukang Becak',
            'Karyawan Swasta', 'Petani', 'Ibu Rumah Tangga', 'Pengemudi Ojek', 'Pekerja Bengkel',
        ];

        $educations = ['SD', 'SMP', 'SMA', 'Tidak Tamat SD'];

        $conditionIds = [
            $categories['HOUSE_CONDITION']['GOOD'],
            $categories['HOUSE_CONDITION']['RR_SURFACE'],
            $categories['HOUSE_CONDITION']['RS_MATERIAL'],
            $categories['HOUSE_CONDITION']['RB'],
        ];

        $floorMaterials = array_values($categories['FLOOR_MATERIAL']);
        $wallMaterials = array_values($categories['WALL_MATERIAL']);
        $roofFrameMaterials = array_values($categories['ROOF_FRAME_MATERIAL']);
        $roofMaterials = array_values($categories['ROOF_MATERIAL']);
        $waterSources = array_values($categories['WATER_SOURCE']);
        $wastewaterDisposals = array_values($categories['WASTEWATER_DISPOSAL']);
        $fecalDisposals = array_values($categories['FECAL_DISPOSAL']);
        $lightingSources = array_values($categories['LIGHTING_SOURCE']);
        $settlementConditions = array_values($categories['SETTLEMENT_CONDITION']);
        $ownershipStatuses = array_values($categories['OWNERSHIP_STATUS']);
        $landStatuses = array_values($categories['LAND_STATUS']);
        $roomFunctionId = $categories['ROOM_FUNCTION']['PERUMAHAN'] ?? null;

        $years = [2023, 2024, 2025, 2026];
        $createdCount = 0;

        for ($i = 1; $i <= 100; $i++) {
            $clientUuid = sprintf('11111111-1111-4111-8111-%012d', $i);

            if (House::where('client_uuid', $clientUuid)->exists()) {
                continue;
            }

            $village = $villages[($i - 1) % $villages->count()];
            $districtName = $village->parent?->name ?? 'Kesambi';
            [$baseLat, $baseLng] = $districtCenters[$districtName] ?? [-6.7220, 108.5550];

            // Variasi koordinat unik dan masih di dalam batas Kota Cirebon
            $angle = ($i * 137.508) * (M_PI / 180);
            $radius = 0.0012 + (($i % 11) * 0.00055);
            $lat = round(max(-6.7490, min(-6.6910, $baseLat + sin($angle) * $radius)), 7);
            $lng = round(max(108.5360, min(108.5790, $baseLng + cos($angle) * $radius)), 7);

            $firstName = $firstNames[$i - 1];
            $lastName = $lastNames[($i * 7 + 3) % count($lastNames)];
            $fullName = $firstName . ' ' . $lastName;

            $districtNum = str_pad((string) (($village->parent_id ?? 56) % 5 + 1), 2, '0', STR_PAD_LEFT);
            $birthDay = str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT);
            $birthMonth = str_pad((string) ((($i * 3) % 12) + 1), 2, '0', STR_PAD_LEFT);
            $birthYearTwo = str_pad((string) ((55 + ($i % 40)) % 100), 2, '0', STR_PAD_LEFT);
            $nik = '3274' . $districtNum . $birthDay . $birthMonth . $birthYearTwo . str_pad((string) $i, 4, '0', STR_PAD_LEFT);

            $street = $streetNames[($i * 3) % count($streetNames)];
            $houseNo = ($i * 3) % 140 + 1;
            $rt = str_pad((string) (($i % 15) + 1), 2, '0', STR_PAD_LEFT);
            $rw = str_pad((string) ((($i + 2) % 12) + 1), 2, '0', STR_PAD_LEFT);
            $block = $blocks[($i + 1) % count($blocks)];

            $surveyYear = $years[($i - 1) % count($years)];
            $areaM2 = round(21 + (($i * 7) % 85) + (($i % 4) * 0.25), 2);
            $occupantCount = ($i % 7) + 1;
            $householdCount = $occupantCount >= 5 && ($i % 3 === 0) ? 2 : 1;

            // Variasi tingkat kerusakan: ~35% berat, ~40% sedang, ~25% ringan
            $tier = $i % 20;
            if ($tier < 7) {
                // Kerusakan berat / prioritas tinggi
                $condPool = [$conditionIds[2], $conditionIds[3], $conditionIds[3], $conditionIds[1]];
                $foundation = $foundations[($i % 3) + 3]; // KAYU, BAMBU, TANPA PONDASI
            } elseif ($tier < 15) {
                // Kerusakan sedang / prioritas sedang
                $condPool = [$conditionIds[1], $conditionIds[2], $conditionIds[1], $conditionIds[0]];
                $foundation = $foundations[$i % 4];
            } else {
                // Kerusakan ringan / prioritas rendah
                $condPool = [$conditionIds[0], $conditionIds[1], $conditionIds[0], $conditionIds[1]];
                $foundation = $foundations[$i % 3];
            }

            $isRealized = ($i % 4 === 0); // 25 unit terealisasi, 75 belum
            $creator = ($i % 3 === 0) ? $adminUser : $surveyorUser;
            $houseCode = $houseDataService->generateUniqueCode($village->id);

            DB::transaction(function () use (
                $houseCode,
                $clientUuid,
                $village,
                $districtName,
                $nik,
                $fullName,
                $street,
                $houseNo,
                $block,
                $rt,
                $rw,
                $areaM2,
                $occupantCount,
                $householdCount,
                $surveyYear,
                $lat,
                $lng,
                $isRealized,
                $fundingSources,
                $adminUser,
                $creator,
                $settlementConditions,
                $roomFunctionId,
                $ownershipStatuses,
                $landStatuses,
                $foundation,
                $condPool,
                $floorMaterials,
                $wallMaterials,
                $roofFrameMaterials,
                $roofMaterials,
                $waterSources,
                $wastewaterDisposals,
                $fecalDisposals,
                $lightingSources,
                $categories,
                $occupations,
                $educations,
                $assessmentService,
                $i
            ) {
                $realizedScore = $isRealized ? ($i % 3) : null;
                $budgetAmount = $isRealized ? (17500000 + (($i % 6) * 2500000)) : null;

                $house = House::create([
                    'client_uuid' => $clientUuid,
                    'region_id' => $village->id,
                    'house_code' => $houseCode,
                    'nik' => $nik,
                    'head_of_household_name' => $fullName,
                    'address' => sprintf('%s No. %d, Kel. %s, Kec. %s, Kota Cirebon', $street, $houseNo, ucwords(strtolower($village->name)), $districtName),
                    'block' => $block,
                    'rt' => $rt,
                    'rw' => $rw,
                    'area_m2' => $areaM2,
                    'occupant_count' => $occupantCount,
                    'household_count' => $householdCount,
                    'survey_year' => $surveyYear,
                    'status' => 'published',
                    'is_public' => true,
                    'realization_status' => $isRealized ? 'realized' : 'not_realized',
                    'realized_at' => $isRealized ? now()->subDays(($i * 5) % 180) : null,
                    'realized_by' => $isRealized ? $adminUser->id : null,
                    'realization_notes' => $isRealized ? 'Perbaikan komponen struktural, atap, dan sanitasi dasar selesai dilaksanakan.' : null,
                    'realized_score' => $realizedScore,
                    'funding_source' => $isRealized ? $fundingSources[$i % count($fundingSources)] : null,
                    'budget_amount' => $budgetAmount,
                    'settlement_condition_id' => $settlementConditions[$i % count($settlementConditions)],
                    'room_function_id' => $roomFunctionId,
                    'ownership_status_id' => $ownershipStatuses[$i % count($ownershipStatuses)],
                    'land_status_id' => $landStatuses[$i % count($landStatuses)],
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'created_by' => $creator->id,
                    'updated_by' => $adminUser->id,
                ]);

                DB::statement(
                    'UPDATE houses SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                    [$lng, $lat, $house->id]
                );

                HouseStructure::create([
                    'house_id' => $house->id,
                    'foundation' => $foundation,
                    'sloof_condition_id' => $condPool[($i + 0) % count($condPool)],
                    'column_condition_id' => $condPool[($i + 1) % count($condPool)],
                    'beam_condition_id' => $condPool[($i + 2) % count($condPool)],
                ]);

                HouseFloor::create([
                    'house_id' => $house->id,
                    'material_id' => $floorMaterials[$i % count($floorMaterials)],
                    'condition_id' => $condPool[($i + 3) % count($condPool)],
                ]);

                HouseWall::create([
                    'house_id' => $house->id,
                    'material_id' => $wallMaterials[($i + 1) % count($wallMaterials)],
                    'condition_id' => $condPool[($i + 1) % count($condPool)],
                ]);

                HouseCeiling::create([
                    'house_id' => $house->id,
                    'condition_id' => $condPool[($i + 2) % count($condPool)],
                ]);

                HouseRoof::create([
                    'house_id' => $house->id,
                    'frame_material_id' => $roofFrameMaterials[$i % count($roofFrameMaterials)],
                    'frame_condition_id' => $condPool[($i + 0) % count($condPool)],
                    'material_id' => $roofMaterials[$i % count($roofMaterials)],
                    'condition_id' => $condPool[($i + 3) % count($condPool)],
                ]);

                $toiletAvailable = ($i % 5 !== 0);
                $toiletTypeId = $toiletAvailable
                    ? ($i % 2 === 0 ? $categories['TOILET_TYPE']['SQUAT'] : $categories['TOILET_TYPE']['SEATED'])
                    : $categories['TOILET_TYPE']['NONE'];

                HouseSanitation::create([
                    'house_id' => $house->id,
                    'water_source_id' => $waterSources[$i % count($waterSources)],
                    'wastewater_disposal_id' => $wastewaterDisposals[$i % count($wastewaterDisposals)],
                    'toilet_available' => $toiletAvailable,
                    'toilet_type_id' => $toiletTypeId,
                    'fecal_disposal_type_id' => $toiletAvailable ? $fecalDisposals[$i % count($fecalDisposals)] : $categories['FECAL_DISPOSAL']['RIVER_SAWAH'],
                    'water_fecal_distance' => ($i % 2 === 0) ? '< 10 meter' : '>= 10 meter',
                ]);

                HouseUtility::create([
                    'house_id' => $house->id,
                    'light_opening' => ($i % 3 === 0) ? 'Tidak Ada' : 'Ada',
                    'ventilation' => ($i % 4 === 0) ? 'Tidak Ada' : 'Ada',
                    'lighting_source_id' => ($i % 10 === 0) ? $categories['LIGHTING_SOURCE']['NON_PLN'] : $lightingSources[0],
                ]);

                HouseOccupant::create([
                    'house_id' => $house->id,
                    'relationship' => 'Kepala Keluarga',
                    'gender' => ($i <= 50) ? 'Laki-laki' : 'Perempuan',
                    'birth_year' => 1958 + ($i % 38),
                    'occupation' => $occupations[$i % count($occupations)],
                    'education' => $educations[$i % count($educations)],
                    'is_primary_contact' => true,
                ]);

                if ($occupantCount > 1) {
                    HouseOccupant::create([
                        'house_id' => $house->id,
                        'relationship' => 'Anggota Keluarga',
                        'gender' => ($i <= 50) ? 'Perempuan' : 'Laki-laki',
                        'birth_year' => 1980 + ($i % 25),
                        'occupation' => $occupations[($i + 3) % count($occupations)],
                        'education' => $educations[($i + 1) % count($educations)],
                        'is_primary_contact' => false,
                    ]);
                }

                $assessmentService->syncAssessment(
                    $house,
                    $adminUser->id,
                    sprintf('Survei faktual dummy #%03d - %s (%d)', $i, ucwords(strtolower($village->name)), $surveyYear),
                    [],
                    sprintf('%d-%02d-%02d', $surveyYear, (($i % 11) + 1), (($i % 27) + 1)),
                    'verified'
                );
            });

            $createdCount++;
        }

        $this->command->info("Berhasil membuat {$createdCount} data dummy RTLH yang beragam dan terpublikasi.");
    }
}
