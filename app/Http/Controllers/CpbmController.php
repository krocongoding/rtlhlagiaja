<?php

namespace App\Http\Controllers;

use App\Http\Requests\CpbmRequest;
use App\Models\Cpbm;
use App\Models\Import;
use App\Models\Region;
use App\Services\CpbmImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

class CpbmController extends Controller
{
    /**
     * Tampilkan daftar basis data CPBM.
     */
    public function index(Request $request)
    {
        $query = Cpbm::with(['district', 'region', 'houses'])
            ->latest('id');

        if ($request->filled('search')) {
            $query->search($request->string('search')->toString());
        }

        if ($request->filled('district_id')) {
            $query->where('district_id', $request->integer('district_id'));
        }

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->integer('region_id'));
        }

        if ($request->filled('survey_status')) {
            $status = $request->string('survey_status')->toString();
            if ($status === 'sudah') {
                $query->has('houses');
            } elseif ($status === 'belum') {
                $query->doesntHave('houses');
            }
        }

        $cpbms = $query->paginate(15)->withQueryString();

        $totalCpbm = Cpbm::count();
        $sudahSurveiCount = Cpbm::has('houses')->count();
        $belumSurveiCount = Cpbm::doesntHave('houses')->count();

        $districts = Region::kotaCirebon()
            ->whereIn('type', ['district', 'kecamatan'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $villages = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('cpbm.index', compact(
            'cpbms',
            'totalCpbm',
            'sudahSurveiCount',
            'belumSurveiCount',
            'districts',
            'villages'
        ));
    }

    /**
     * Halaman form tambah CPBM baru.
     */
    public function create()
    {
        $districts = Region::kotaCirebon()
            ->whereIn('type', ['district', 'kecamatan'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $villages = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('cpbm.create', [
            'cpbm' => new Cpbm(),
            'districts' => $districts,
            'villages' => $villages,
        ]);
    }

    /**
     * Simpan data CPBM baru.
     */
    public function store(CpbmRequest $request)
    {
        $validated = $request->validated();

        // Otomatis tentukan district_id jika kelurahan dipilih
        if (empty($validated['district_id']) && !empty($validated['region_id'])) {
            $village = Region::find($validated['region_id']);
            if ($village && $village->parent_id) {
                $validated['district_id'] = $village->parent_id;
            }
        }

        $validated['created_by'] = auth()->id();
        $validated['updated_by'] = auth()->id();

        $cpbm = Cpbm::create($validated);
        $cpbm->load(['district', 'region']);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Data CPBM berhasil disimpan.',
                'cpbm' => [
                    'id' => $cpbm->id,
                    'nik' => $cpbm->nik,
                    'name' => $cpbm->name,
                    'phone' => $cpbm->phone,
                    'address' => $cpbm->address,
                    'rt' => $cpbm->rt,
                    'rw' => $cpbm->rw,
                    'district_name' => $cpbm->district?->name,
                    'village_name' => $cpbm->region?->name,
                    'region_id' => $cpbm->region_id,
                    'full_address' => $cpbm->full_address,
                ],
            ], 201);
        }

        return redirect()
            ->route('cpbm.index')
            ->with('ok', 'Data CPBM berhasil ditambahkan.');
    }

    /**
     * Detail CPBM dan daftar survei yang terhubung.
     */
    public function show(Cpbm $cpbm)
    {
        $cpbm->load(['district', 'region', 'creator', 'houses.region', 'houses.latestAssessment']);

        return view('cpbm.show', compact('cpbm'));
    }

    /**
     * Halaman edit data CPBM.
     */
    public function edit(Cpbm $cpbm)
    {
        $districts = Region::kotaCirebon()
            ->whereIn('type', ['district', 'kecamatan'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $villages = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('cpbm.edit', compact('cpbm', 'districts', 'villages'));
    }

    /**
     * Perbarui data CPBM.
     */
    public function update(CpbmRequest $request, Cpbm $cpbm)
    {
        $validated = $request->validated();

        if (empty($validated['district_id']) && !empty($validated['region_id'])) {
            $village = Region::find($validated['region_id']);
            if ($village && $village->parent_id) {
                $validated['district_id'] = $village->parent_id;
            }
        }

        $validated['updated_by'] = auth()->id();
        $cpbm->update($validated);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Data CPBM berhasil diperbarui.',
                'cpbm' => $cpbm,
            ]);
        }

        return redirect()
            ->route('cpbm.index')
            ->with('ok', 'Data CPBM berhasil diperbarui.');
    }

    /**
     * Hapus data CPBM.
     */
    public function destroy(Cpbm $cpbm)
    {
        if ($cpbm->houses()->exists()) {
            return back()->with('error', 'Data CPBM ini telah terhubung dengan data rumah RTLH dan tidak dapat dihapus langsung.');
        }

        $cpbm->delete();

        return redirect()
            ->route('cpbm.index')
            ->with('ok', 'Data CPBM berhasil dihapus.');
    }

    /**
     * Endpoint API JSON untuk pencarian langsung CPBM (autocomplete) pada form rumah.
     */
    public function search(Request $request): JsonResponse
    {
        $keyword = trim($request->string('q')->toString());

        if (strlen($keyword) < 1) {
            return response()->json([]);
        }

        $results = Cpbm::with(['district', 'region'])
            ->withExists('houses')
            ->search($keyword)
            ->limit(15)
            ->get()
            ->map(function (Cpbm $cpbm) {
                return [
                    'id' => $cpbm->id,
                    'nik' => $cpbm->nik,
                    'name' => $cpbm->name,
                    'phone' => $cpbm->phone,
                    'address' => $cpbm->address,
                    'rt' => $cpbm->rt,
                    'rw' => $cpbm->rw,
                    'district_name' => $cpbm->district?->name,
                    'village_name' => $cpbm->region?->name,
                    'region_id' => $cpbm->region_id,
                    'full_address' => $cpbm->full_address,
                    'has_house' => (bool) $cpbm->houses_exists,
                ];
            });

        return response()->json($results);
    }

    /**
     * Halaman form import CPBM massal dari file Excel (.xlsx) atau CSV.
     */
    public function importForm(Request $request)
    {
        if ($request->boolean('reset')) {
            session()->forget('cpbm_import_preview');

            return redirect()->route('cpbm.import');
        }

        $preview = session('cpbm_import_preview');

        $recentImports = Import::with('user')
            ->whereIn('file_type', ['xlsx', 'csv', 'txt'])
            ->latest('id')
            ->limit(5)
            ->get();

        $villages = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->with('parent')
            ->orderBy('code')
            ->get();

        return view('cpbm.import', compact('preview', 'recentImports', 'villages'));
    }

    /**
     * Parsing & validasi awal file Excel/CSV sebelum disimpan ke database.
     */
    public function importPreview(Request $request, CpbmImportService $importService)
    {
        $request->validate([
            'excel_file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:5120'],
            'duplicate_mode' => ['nullable', 'string', 'in:update,skip'],
        ], [
            'excel_file.required' => 'Pilih file Excel (.xlsx) atau CSV terlebih dahulu.',
            'excel_file.mimes' => 'Format file harus .xlsx atau .csv.',
            'excel_file.max' => 'Ukuran file maksimal 5 MB.',
        ]);

        $duplicateMode = $request->input('duplicate_mode', 'update');

        try {
            $analysis = $importService->analyze($request->file('excel_file'), $duplicateMode);
        } catch (RuntimeException $e) {
            return back()
                ->with('error', $e->getMessage())
                ->withInput();
        }

        $token = (string) Str::uuid();
        session()->put('cpbm_import_preview', [
            'token' => $token,
            ...$analysis,
        ]);

        return redirect()->route('cpbm.import');
    }

    /**
     * Eksekusi penyimpanan data CPBM hasil import (dari token preview atau upload langsung).
     */
    public function importStore(Request $request, CpbmImportService $importService)
    {
        $duplicateMode = $request->input('duplicate_mode', 'update');

        if ($request->hasFile('excel_file')) {
            $request->validate([
                'excel_file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:5120'],
                'duplicate_mode' => ['nullable', 'string', 'in:update,skip'],
            ], [
                'excel_file.required' => 'Pilih file Excel (.xlsx) atau CSV terlebih dahulu.',
                'excel_file.mimes' => 'Format file harus .xlsx atau .csv.',
                'excel_file.max' => 'Ukuran file maksimal 5 MB.',
            ]);

            try {
                $analysis = $importService->analyze($request->file('excel_file'), $duplicateMode);
            } catch (RuntimeException $e) {
                return back()
                    ->with('error', $e->getMessage())
                    ->withInput();
            }

            $rows = $analysis['rows'];
            $fileName = $analysis['file_name'];
            $fileType = $analysis['file_type'];
        } else {
            $preview = session('cpbm_import_preview');
            $token = (string) $request->input('preview_token', '');

            if (! is_array($preview) || $token === '' || ! hash_equals((string) ($preview['token'] ?? ''), $token)) {
                return redirect()
                    ->route('cpbm.import')
                    ->with('error', 'Sesi pratinjau import telah kedaluwarsa. Silakan unggah ulang file Excel Anda.');
            }

            $rows = $preview['rows'] ?? [];
            $fileName = (string) ($preview['file_name'] ?? 'import_cpbm.xlsx');
            $fileType = (string) ($preview['file_type'] ?? 'xlsx');
            $duplicateMode = (string) ($preview['duplicate_mode'] ?? $duplicateMode);
        }

        $hasReadyRows = collect($rows)->contains(fn ($r) => in_array($r['status'] ?? '', ['create', 'update'], true));
        if (! $hasReadyRows) {
            return redirect()
                ->route('cpbm.import')
                ->with('error', 'Tidak ada baris valid yang dapat disimpan. Perbaiki data pada file Excel lalu unggah ulang.');
        }

        $result = $importService->commit(
            $rows,
            $request->user(),
            $fileName,
            $fileType,
            $duplicateMode
        );

        session()->forget('cpbm_import_preview');

        $parts = [];
        if ($result['created'] > 0) {
            $parts[] = "{$result['created']} data baru ditambahkan";
        }
        if ($result['updated'] > 0) {
            $parts[] = "{$result['updated']} data diperbarui";
        }
        if ($result['skipped'] > 0) {
            $parts[] = "{$result['skipped']} dilewati";
        }
        if ($result['failed'] > 0) {
            $parts[] = "{$result['failed']} baris gagal/error";
        }

        $summaryText = ! empty($parts) ? implode(', ', $parts) : 'Tidak ada perubahan data';

        return redirect()
            ->route('cpbm.index')
            ->with('ok', "Import CPBM berhasil: {$summaryText}.");
    }

    /**
     * Download template Excel (.xlsx) resmi untuk import massal CPBM.
     */
    public function downloadExcelTemplate(CpbmImportService $importService)
    {
        $binary = $importService->buildExcelTemplate();

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="template_cpbm_rtlh.xlsx"',
            'Content-Length' => (string) strlen($binary),
        ]);
    }

    /**
     * Download template CSV untuk import massal CPBM.
     */
    public function downloadCsvTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="template_cpbm_rtlh.csv"',
        ];

        $sampleVillage = Region::kotaCirebon()
            ->whereIn('type', ['village', 'desa'])
            ->where('is_active', true)
            ->with('parent')
            ->orderBy('code')
            ->first();

        $districtName = $sampleVillage?->parent?->name ?? 'Kejaksan';
        $villageName = $sampleVillage?->name ?? 'KESENDEN';

        $callback = function () use ($districtName, $villageName) {
            $file = fopen('php://output', 'w');
            fputs($file, "\xEF\xBB\xBF");
            fputcsv($file, ['nik', 'nama', 'alamat', 'rt', 'rw', 'kecamatan', 'kelurahan', 'no_hp', 'latitude', 'longitude', 'catatan']);
            fputcsv($file, ["'3274011234560001", 'Bapak Ahmad Subagja', 'Jl. Siliwangi Gang Melati No. 12', "'001", "'003", $districtName, $villageName, "'081234567890", '-6.706500', '108.556200', 'Contoh baris (boleh dihapus/diganti)']);
            fputcsv($file, ["'3274011234560002", 'Ibu Siti Aminah', 'Jl. Kartini Blok Cempaka No. 5', "'002", "'004", $districtName, $villageName, "'085298765432", '', '', 'Koordinat opsional']);
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
