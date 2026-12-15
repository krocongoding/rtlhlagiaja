<?php

namespace App\Services;

use App\Models\Cpbm;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds CPBM rows that are probably the same warga entered twice — the
 * classic result of importing one sheet per petugas. Exact-NIK duplicates
 * are already prevented at import; this catches near-duplicates: NIK off by
 * a digit, name spelled differently, same phone, same address + RT/RW.
 */
class CpbmDuplicateService
{
    /** Minimum score (0-100) for a pair to be reported. */
    private const THRESHOLD = 55;

    /**
     * @return array<int, array{a: Cpbm, b: Cpbm, score: int, reasons: array<int, string>}>
     */
    public function findCandidates(int $limit = 100): array
    {
        $cpbms = Cpbm::query()
            ->with(['region', 'district'])
            ->orderBy('id')
            ->get(['id', 'nik', 'name', 'address', 'rt', 'rw', 'district_id', 'region_id', 'phone', 'created_at']);

        $ignored = DB::table('cpbm_duplicate_ignores')
            ->get(['cpbm_a_id', 'cpbm_b_id'])
            ->map(fn ($row) => $row->cpbm_a_id . ':' . $row->cpbm_b_id)
            ->flip();

        $pairs = [];
        foreach ($this->candidatePairs($cpbms) as [$a, $b]) {
            $key = min($a->id, $b->id) . ':' . max($a->id, $b->id);
            if (isset($pairs[$key]) || isset($ignored[$key])) {
                continue;
            }

            [$score, $reasons] = $this->scorePair($a, $b);
            if ($score >= self::THRESHOLD) {
                $pairs[$key] = ['a' => $a, 'b' => $b, 'score' => $score, 'reasons' => $reasons];
            }
        }

        $pairs = array_values($pairs);
        usort($pairs, fn ($x, $y) => $y['score'] <=> $x['score']);

        return array_slice($pairs, 0, $limit);
    }

    /**
     * Merge $drop into $keep: fill empty fields from $drop, move its houses,
     * then delete $drop. Non-empty fields on $keep always win.
     */
    public function merge(Cpbm $keep, Cpbm $drop, int $userId): void
    {
        DB::transaction(function () use ($keep, $drop, $userId) {
            foreach (['nik', 'address', 'rt', 'rw', 'district_id', 'region_id', 'phone', 'latitude', 'longitude', 'notes'] as $field) {
                if (empty($keep->{$field}) && ! empty($drop->{$field})) {
                    $keep->{$field} = $drop->{$field};
                }
            }
            if ($keep->name === '(Belum ada nama)' && $drop->name !== '(Belum ada nama)') {
                $keep->name = $drop->name;
            }
            $keep->updated_by = $userId;
            $keep->save();

            DB::table('houses')->where('cpbm_id', $drop->id)->update(['cpbm_id' => $keep->id]);
            DB::table('cpbm_duplicate_ignores')
                ->where('cpbm_a_id', $drop->id)
                ->orWhere('cpbm_b_id', $drop->id)
                ->delete();

            $drop->delete();
        });
    }

    public function ignorePair(int $aId, int $bId, int $userId): void
    {
        DB::table('cpbm_duplicate_ignores')->insertOrIgnore([
            'cpbm_a_id' => min($aId, $bId),
            'cpbm_b_id' => max($aId, $bId),
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Blocking: only compare rows that share a phone, NIK prefix, RT/RW +
     * kelurahan, or first name token + kelurahan. Keeps this fast on
     * thousands of rows instead of comparing every pair.
     *
     * @param  Collection<int, Cpbm>  $cpbms
     * @return array<int, array{0: Cpbm, 1: Cpbm}>
     */
    private function candidatePairs(Collection $cpbms): array
    {
        $blocks = [];
        foreach ($cpbms as $cpbm) {
            foreach ($this->blockKeys($cpbm) as $key) {
                $blocks[$key][] = $cpbm;
            }
        }

        $pairs = [];
        foreach ($blocks as $members) {
            $count = count($members);
            if ($count < 2 || $count > 200) {
                continue;
            }
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $key = min($members[$i]->id, $members[$j]->id) . ':' . max($members[$i]->id, $members[$j]->id);
                    $pairs[$key] = [$members[$i], $members[$j]];
                }
            }
        }

        return array_values($pairs);
    }

    /** @return array<int, string> */
    private function blockKeys(Cpbm $cpbm): array
    {
        $keys = [];

        $phone = preg_replace('/\D+/', '', (string) $cpbm->phone) ?? '';
        if (strlen($phone) >= 9) {
            $keys[] = 'phone:' . substr($phone, -9);
        }

        $nik = preg_replace('/\D+/', '', (string) $cpbm->nik) ?? '';
        if (strlen($nik) >= 12) {
            $keys[] = 'nik12:' . substr($nik, 0, 12);
            $keys[] = 'niklast:' . substr($nik, -6);
        }

        if ($cpbm->region_id && $cpbm->rt && $cpbm->rw) {
            $keys[] = "rtrw:{$cpbm->region_id}:{$cpbm->rt}/{$cpbm->rw}";
        }

        $firstToken = $this->normalizeName($cpbm->name);
        $firstToken = explode(' ', $firstToken)[0] ?? '';
        if ($firstToken !== '' && $cpbm->region_id) {
            $keys[] = "name:{$cpbm->region_id}:{$firstToken}";
        }
        if ($firstToken !== '' && $nik !== '') {
            $keys[] = "namelast:{$firstToken}:" . substr($nik, -4);
        }

        return $keys;
    }

    /** @return array{0: int, 1: array<int, string>} */
    private function scorePair(Cpbm $a, Cpbm $b): array
    {
        $score = 0;
        $reasons = [];

        $nikA = preg_replace('/\D+/', '', (string) $a->nik) ?? '';
        $nikB = preg_replace('/\D+/', '', (string) $b->nik) ?? '';
        if ($nikA !== '' && $nikA === $nikB) {
            $score += 60;
            $reasons[] = 'NIK sama persis';
        } elseif (strlen($nikA) >= 12 && strlen($nikB) >= 12) {
            $distance = levenshtein($nikA, $nikB);
            if ($distance === 1) {
                $score += 45;
                $reasons[] = 'NIK beda 1 digit (kemungkinan salah ketik)';
            } elseif ($distance === 2) {
                $score += 30;
                $reasons[] = 'NIK beda 2 digit';
            }
        }

        $nameA = $this->normalizeName($a->name);
        $nameB = $this->normalizeName($b->name);
        if ($nameA !== '' && $nameA === $nameB) {
            $score += 35;
            $reasons[] = 'Nama sama persis';
        } elseif ($nameA !== '' && $nameB !== '') {
            similar_text($nameA, $nameB, $percent);
            if ($percent >= 85) {
                $score += 28;
                $reasons[] = 'Nama sangat mirip (' . round($percent) . '%)';
            } elseif ($percent >= 75) {
                $score += 18;
                $reasons[] = 'Nama mirip (' . round($percent) . '%)';
            }
        }

        $phoneA = preg_replace('/\D+/', '', (string) $a->phone) ?? '';
        $phoneB = preg_replace('/\D+/', '', (string) $b->phone) ?? '';
        if (strlen($phoneA) >= 9 && substr($phoneA, -9) === substr($phoneB, -9)) {
            $score += 30;
            $reasons[] = 'Nomor HP sama';
        }

        if ($a->region_id && $a->region_id === $b->region_id) {
            $score += 8;
            if ($a->rt && $a->rt === $b->rt && $a->rw && $a->rw === $b->rw) {
                $score += 12;
                $reasons[] = 'Kelurahan dan RT/RW sama';
            }
        }

        $addressA = $this->normalizeName((string) $a->address);
        $addressB = $this->normalizeName((string) $b->address);
        if ($addressA !== '' && $addressB !== '') {
            similar_text($addressA, $addressB, $percent);
            if ($percent >= 80) {
                $score += 20;
                $reasons[] = 'Alamat sangat mirip (' . round($percent) . '%)';
            }
        }

        return [min($score, 100), $reasons];
    }

    private function normalizeName(string $name): string
    {
        $clean = strtoupper(trim($name));
        $clean = preg_replace('/[^A-Z0-9 ]+/', ' ', $clean) ?? '';
        // Common gelar/prefix noise in Indonesian name lists.
        $clean = preg_replace('/\b(H|HJ|DRS|DR|IR|ST|SE|SH|MPD|SPD)\b/', ' ', $clean) ?? $clean;

        return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
    }
}
