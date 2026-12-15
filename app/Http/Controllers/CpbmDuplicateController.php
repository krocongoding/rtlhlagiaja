<?php

namespace App\Http\Controllers;

use App\Models\Cpbm;
use App\Services\AuditLogger;
use App\Services\CpbmDuplicateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CpbmDuplicateController extends Controller
{
    public function __construct(private CpbmDuplicateService $duplicates) {}

    public function index(): View
    {
        return view('cpbm.duplicates', [
            'pairs' => $this->duplicates->findCandidates(),
            'totalCpbm' => Cpbm::count(),
        ]);
    }

    public function merge(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403, 'Hanya admin yang dapat menggabungkan data CPBM.');

        $validated = $request->validate([
            'keep_id' => 'required|integer|exists:cpbms,id',
            'drop_id' => 'required|integer|exists:cpbms,id|different:keep_id',
        ]);

        $keep = Cpbm::findOrFail($validated['keep_id']);
        $drop = Cpbm::findOrFail($validated['drop_id']);

        AuditLogger::log($request->user(), 'MERGE_CPBM_DUPLICATE', 'Cpbm', $keep->id, null, [
            'merged_from_id' => $drop->id,
            'merged_from_name' => $drop->name,
        ]);

        $this->duplicates->merge($keep, $drop, $request->user()->id);

        return redirect()->route('cpbm.duplicates')
            ->with('ok', "Data \"{$drop->name}\" digabungkan ke \"{$keep->name}\" dan duplikatnya dihapus.");
    }

    public function ignore(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403, 'Hanya admin yang dapat menandai pasangan duplikat.');

        $validated = $request->validate([
            'a_id' => 'required|integer|exists:cpbms,id',
            'b_id' => 'required|integer|exists:cpbms,id|different:a_id',
        ]);

        $this->duplicates->ignorePair($validated['a_id'], $validated['b_id'], $request->user()->id);

        return redirect()->route('cpbm.duplicates')
            ->with('ok', 'Pasangan ditandai bukan duplikat dan tidak akan ditampilkan lagi.');
    }
}
