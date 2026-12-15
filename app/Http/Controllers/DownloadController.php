<?php

namespace App\Http\Controllers;

use App\Models\House;
use App\Services\SpreadsheetService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadController extends Controller
{
    public function csv(Request $request): StreamedResponse
    {
        $query = $this->buildPublicQuery($request);

        return response()->streamDownload(
            function () use ($query) {
                $output = fopen('php://output', 'w');

                // UTF-8 BOM agar Excel membaca karakter UTF-8 dengan benar.
                fwrite($output, "\xEF\xBB\xBF");

                // Gunakan delimiter titik koma (;) agar langsung rapi per kolom di Excel regional Indonesia.
                fputcsv($output, $this->exportHeaders(), ';');

                $rowNumber = 1;
                foreach ($query->cursor() as $house) {
                    fputcsv($output, $this->mapHouseRow($house, $rowNumber++), ';');
                }

                fclose($output);
            },
            'rtlh-cirebon.csv',
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]
        );
    }

    public function excel(Request $request, SpreadsheetService $spreadsheet): Response
    {
        $houses = $this->buildPublicQuery($request)->get();

        $dataRows = [$this->exportHeaders()];
        $byDistrict = [];
        $byYear = [];
        $byPriority = [];
        $realizedCount = 0;

        foreach ($houses as $index => $house) {
            $dataRows[] = $this->mapHouseRow($house, $index + 1);

            $district = $house->region?->parent?->name ?? 'Tidak Diketahui';
            $byDistrict[$district] = ($byDistrict[$district] ?? 0) + 1;

            $year = (string) ($house->survey_year ?? '-');
            $byYear[$year] = ($byYear[$year] ?? 0) + 1;

            $priority = ucfirst((string) ($house->latestAssessment?->priority_level ?? 'Belum Dinilai'));
            $byPriority[$priority] = ($byPriority[$priority] ?? 0) + 1;

            if ($house->realization_status === 'realized') {
                $realizedCount++;
            }
        }

        ksort($byDistrict);
        krsort($byYear);

        $summaryRows = [
            ['Ringkasan Dataset RTLH Kota Cirebon', 'Nilai'],
            ['Tanggal Unduh', now()->format('d/m/Y H:i')],
            ['Total Unit RTLH Terpublikasi', (string) $houses->count()],
            ['Sudah Terealisasi', (string) $realizedCount],
            ['Belum Terealisasi', (string) ($houses->count() - $realizedCount)],
            ['', ''],
            ['Rekap per Kecamatan', 'Jumlah Unit'],
        ];

        foreach ($byDistrict as $name => $count) {
            $summaryRows[] = [$name, (string) $count];
        }

        $summaryRows[] = ['', ''];
        $summaryRows[] = ['Rekap per Tahun Survei', 'Jumlah Unit'];
        foreach ($byYear as $year => $count) {
            $summaryRows[] = [$year, (string) $count];
        }

        $summaryRows[] = ['', ''];
        $summaryRows[] = ['Rekap per Prioritas', 'Jumlah Unit'];
        foreach ($byPriority as $priority => $count) {
            $summaryRows[] = [$priority, (string) $count];
        }

        $binary = $spreadsheet->buildXlsx([
            [
                'name' => 'Data RTLH',
                'rows' => $dataRows,
                'textColumns' => [0, 1, 4],
            ],
            [
                'name' => 'Ringkasan',
                'rows' => $summaryRows,
            ],
        ]);

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="rtlh-cirebon.xlsx"',
            'Content-Length' => (string) strlen($binary),
        ]);
    }

    private function buildPublicQuery(Request $request): Builder
    {
        $query = House::query()
            ->with([
                'region.parent',
                'structure.sloofCondition',
                'structure.columnCondition',
                'structure.beamCondition',
                'floor.material',
                'floor.condition',
                'wall.material',
                'wall.condition',
                'ceiling.condition',
                'roof.frameMaterial',
                'roof.frameCondition',
                'roof.material',
                'roof.condition',
                'sanitation.waterSource',
                'sanitation.wastewaterDisposal',
                'sanitation.toiletType',
                'sanitation.fecalDisposalType',
                'utility.lightingSource',
                'settlementCondition',
                'ownershipStatus',
                'landStatus',
                'latestAssessment',
            ])
            ->where('is_public', true)
            ->where('status', 'published');

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where('house_code', 'ilike', '%' . $search . '%');
        }

        if ($request->filled('year')) {
            $query->where('survey_year', $request->integer('year'));
        }

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->integer('region_id'));
        }

        return $query
            ->orderByDesc('survey_year')
            ->orderBy('house_code');
    }

    /**
     * @return array<int, string>
     */
    private function exportHeaders(): array
    {
        return [
            'No',
            'Kode RTLH',
            'Kecamatan',
            'Kelurahan',
            'Tahun Survei',
            'Luas Bangunan (m2)',
            'Jumlah Penghuni',
            'Jumlah KK',
            'Status Publikasi',
            'Status Realisasi',
            'Sumber Anggaran',
            'Skor Kerusakan',
            'Prioritas',
            'Kawasan Permukiman',
            'Status Penguasaan Rumah',
            'Status Penguasaan Tanah',
            'Jenis Pondasi',
            'Kondisi Sloof',
            'Kondisi Kolom',
            'Kondisi Balok',
            'Kondisi Rangka Atap',
            'Material Lantai',
            'Kondisi Lantai',
            'Material Dinding',
            'Kondisi Dinding',
            'Kondisi Plafon',
            'Material Atap',
            'Kondisi Atap',
            'Ketersediaan Jamban',
            'Jenis Jamban',
            'TPA Tinja',
            'Sumber Air Minum',
            'Saluran Pembuangan Limbah',
            'Sumber Penerangan',
            'Bukaan Cahaya',
            'Ventilasi',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function mapHouseRow(House $house, int $rowNumber): array
    {
        $toiletAvailable = $house->sanitation?->toilet_available;

        return [
            (string) $rowNumber,
            (string) ($house->house_code ?? '-'),
            (string) ($house->region?->parent?->name ?? '-'),
            (string) ($house->region?->name ?? '-'),
            (string) ($house->survey_year ?? '-'),
            $house->area_m2 !== null ? number_format((float) $house->area_m2, 2, '.', '') : '-',
            $house->occupant_count !== null ? (string) $house->occupant_count : '-',
            $house->household_count !== null ? (string) $house->household_count : '-',
            $house->status === 'published' ? 'Terpublikasi' : ucfirst((string) $house->status),
            $house->realization_status === 'realized' ? 'Sudah Terealisasi' : 'Belum Terealisasi',
            (string) ($house->funding_source ?: '-'),
            $house->latestAssessment?->score !== null ? (string) (int) round((float) $house->latestAssessment->score) : '-',
            $house->latestAssessment?->priority_level ? ucfirst($house->latestAssessment->priority_level) : '-',
            (string) ($house->settlementCondition?->label ?? '-'),
            (string) ($house->ownershipStatus?->label ?? '-'),
            (string) ($house->landStatus?->label ?? '-'),
            (string) ($house->structure?->foundation ?? '-'),
            (string) ($house->structure?->sloofCondition?->label ?? '-'),
            (string) ($house->structure?->columnCondition?->label ?? '-'),
            (string) ($house->structure?->beamCondition?->label ?? '-'),
            (string) ($house->roof?->frameCondition?->label ?? '-'),
            (string) ($house->floor?->material?->label ?? '-'),
            (string) ($house->floor?->condition?->label ?? '-'),
            (string) ($house->wall?->material?->label ?? '-'),
            (string) ($house->wall?->condition?->label ?? '-'),
            (string) ($house->ceiling?->condition?->label ?? '-'),
            (string) ($house->roof?->material?->label ?? '-'),
            (string) ($house->roof?->condition?->label ?? '-'),
            $toiletAvailable === null ? '-' : ($toiletAvailable ? 'Ada' : 'Tidak Punya'),
            (string) ($house->sanitation?->toiletType?->label ?? '-'),
            (string) ($house->sanitation?->fecalDisposalType?->label ?? '-'),
            (string) ($house->sanitation?->waterSource?->label ?? '-'),
            (string) ($house->sanitation?->wastewaterDisposal?->label ?? '-'),
            (string) ($house->utility?->lightingSource?->label ?? '-'),
            (string) ($house->utility?->light_opening ?? '-'),
            (string) ($house->utility?->ventilation ?? '-'),
        ];
    }
}
