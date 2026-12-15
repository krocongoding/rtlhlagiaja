<x-app-layout title="Deteksi Duplikat CPBM | Teras Rutilahu Cirebon">

    <div class="pagehead">
        <div>
            <h1>Deteksi Duplikat CPBM</h1>
            <p class="muted">
                Pasangan data yang kemungkinan warga yang sama terinput dua kali
                (NIK beda satu digit, nama beda ejaan, nomor HP sama, atau alamat dan RT/RW sama).
                Periksa dulu sebelum menggabungkan — penggabungan menghapus data duplikatnya.
            </p>
        </div>
        <div class="actions" style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="{{ route('cpbm.index') }}" class="btn">Kembali ke Basis Data</a>
        </div>
    </div>

    @if(session('ok'))
        <div class="alert ok" style="margin-bottom: 20px;"><div>{{ session('ok') }}</div></div>
    @endif

    <div class="card" style="padding: 16px 20px; margin-bottom: 20px;">
        <div class="muted" style="font-size: 11px; font-weight: 800; text-transform: uppercase;">Kemungkinan Duplikat</div>
        <div style="font-size: 26px; font-weight: 900; color: var(--slate-900); margin-top: 4px;">{{ count($pairs) }} pasangan</div>
        <div class="muted" style="font-size: 11px; margin-top: 2px;">dari {{ number_format($totalCpbm) }} data CPBM terdata</div>
    </div>

    @forelse($pairs as $pair)
        <div class="card" style="padding: 20px; margin-bottom: 16px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <div style="font-weight:800; color:var(--slate-900);">
                    Kemiripan {{ $pair['score'] }}%
                    <span class="muted" style="font-weight:400; font-size:13px;">— {{ implode('; ', $pair['reasons']) }}</span>
                </div>
                <form method="POST" action="{{ route('cpbm.duplicates.ignore') }}">
                    @csrf
                    <input type="hidden" name="a_id" value="{{ $pair['a']->id }}">
                    <input type="hidden" name="b_id" value="{{ $pair['b']->id }}">
                    <button type="submit" class="btn small">Bukan Duplikat</button>
                </form>
            </div>

            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:16px;">
                @foreach(['a' => $pair['b'], 'b' => $pair['a']] as $side => $other)
                    @php $cpbm = $pair[$side]; @endphp
                    <div style="border:1px solid var(--slate-200); border-radius:10px; padding:16px;">
                        <div style="font-weight:800; font-size:15px; color:var(--slate-900);">{{ $cpbm->name }}</div>
                        <table style="width:100%; font-size:13px; margin-top:10px; border-collapse:collapse;">
                            <tr><td class="muted" style="padding:3px 0; width:110px;">NIK</td><td style="font-family:monospace; font-weight:700;">{{ $cpbm->nik ?: '-' }}</td></tr>
                            <tr><td class="muted" style="padding:3px 0;">Alamat</td><td>{{ $cpbm->address ?: '-' }}@if($cpbm->rt || $cpbm->rw) <span class="muted">(RT {{ $cpbm->rt ?? '-' }} / RW {{ $cpbm->rw ?? '-' }})</span>@endif</td></tr>
                            <tr><td class="muted" style="padding:3px 0;">Kelurahan</td><td>{{ $cpbm->region?->name ?? '-' }}{{ $cpbm->district ? ', Kec. ' . $cpbm->district->name : '' }}</td></tr>
                            <tr><td class="muted" style="padding:3px 0;">No. HP</td><td>{{ $cpbm->phone ?: '-' }}</td></tr>
                            <tr><td class="muted" style="padding:3px 0;">Terdaftar</td><td>{{ $cpbm->created_at?->format('d-m-Y') ?? '-' }}</td></tr>
                        </table>
                        <div style="display:flex; gap:8px; margin-top:14px; flex-wrap:wrap;">
                            <form method="POST" action="{{ route('cpbm.duplicates.merge') }}"
                                  onsubmit="return confirm('Gabungkan data sebelah ke data ini? Data sebelah akan dihapus, data survei rumahnya dipindahkan ke sini.')">
                                @csrf
                                <input type="hidden" name="keep_id" value="{{ $cpbm->id }}">
                                <input type="hidden" name="drop_id" value="{{ $other->id }}">
                                <button type="submit" class="btn small primary">Pertahankan Ini, Gabung Sebelah</button>
                            </form>
                            <a href="{{ route('cpbm.show', $cpbm) }}" class="btn small">Detail</a>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @empty
        <div class="card" style="padding: 36px; text-align:center; color:var(--slate-500);">
            Tidak ada kemungkinan duplikat yang terdeteksi. Data CPBM bersih.
        </div>
    @endforelse

</x-app-layout>
