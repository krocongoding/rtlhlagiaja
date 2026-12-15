<x-app-layout title="Import Excel / CSV CPBM | Teras Rutilahu Cirebon">

    <div class="pagehead">
        <div>
            <h1>Import Data Calon Penerima Bantuan (CPBM)</h1>
            <p class="muted">
                Unggah file Microsoft Excel (<code>.xlsx</code>) atau <code>.csv</code> untuk mengisi dan memperbarui banyak data CPBM sekaligus tanpa input satu per satu.
            </p>
        </div>

        <div class="actions" style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="{{ route('cpbm.index') }}" class="btn">
                Kembali ke Daftar
            </a>
            <a href="{{ route('cpbm.template.excel') }}" class="btn" style="background:#15803d; color:#ffffff; border-color:#15803d; font-weight:700;">
                Download Template Excel (.xlsx)
            </a>
            <a href="{{ route('cpbm.template.csv') }}" class="btn" style="background:#0284c7; color:#ffffff; border-color:#0284c7; font-weight:700;">
                Template CSV
            </a>
        </div>
    </div>

    {{-- FLASH & VALIDATION ERRORS --}}
    @if(session('error') || session('err'))
        <div class="alert danger" style="margin-bottom: 20px; border-left: 4px solid #b91c1c;">
            <div>{{ session('error') ?? session('err') }}</div>
        </div>
    @endif

    @if ($errors->any())
        <div class="alert danger" style="margin-bottom: 20px; border-left: 4px solid #b91c1c;">
            <div>
                <strong>Terdapat kesalahan pada unggahan:</strong>
                <ul style="margin:6px 0 0 16px; font-size:13px;">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    {{-- ============================================================
         SECTION PREVIEW HASIL VALIDASI (MUNCUL SETELAH UPLOAD)
         ============================================================ --}}
    @if(!empty($preview))
        @php
            $summary = $preview['summary'] ?? [];
            $rows = $preview['rows'] ?? [];
            $readyCount = (int) ($summary['ready_count'] ?? 0);
        @endphp

        <div class="card" style="padding:24px; margin-bottom:24px; border:2px solid var(--primary-500);">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:14px; margin-bottom:20px;">
                <div>
                    <div style="font-size:11px; font-weight:800; text-transform:uppercase; color:var(--primary-700); letter-spacing:0.5px;">
                        Hasil Pratinjau & Validasi Berkas
                    </div>
                    <h2 style="margin:4px 0 2px 0; font-size:19px; font-weight:800; color:var(--slate-900);">
                        {{ $preview['file_name'] ?? 'File Excel' }}
                    </h2>
                    <p class="muted" style="margin:0; font-size:13px;">
                        Mode NIK duplikat:
                        <strong>{{ ($preview['duplicate_mode'] ?? 'update') === 'update' ? 'Perbarui data CPBM yang sudah ada' : 'Lewati NIK yang sudah ada' }}</strong>
                    </p>
                </div>

                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                    <a href="{{ route('cpbm.import', ['reset' => 1]) }}" class="btn">
                        Unggah File Lain
                    </a>

                    @if($readyCount > 0)
                        <form method="POST" action="{{ route('cpbm.import.store') }}" style="display:inline;">
                            @csrf
                            <input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                            <button type="submit" class="btn primary" style="font-weight:800;">
                                Konfirmasi & Simpan {{ number_format($readyCount) }} Data Valid
                            </button>
                        </form>
                    @endif
                </div>
            </div>

            {{-- RINGKASAN ANGKA --}}
            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:12px; margin-bottom:20px;">
                <div style="background:var(--slate-50); border:1px solid var(--slate-200); border-radius:10px; padding:12px 14px;">
                    <div class="muted" style="font-size:11px; font-weight:700; text-transform:uppercase;">Total Baris</div>
                    <div style="font-size:22px; font-weight:900; color:var(--slate-900);">{{ number_format($summary['total_rows'] ?? 0) }}</div>
                </div>
                <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:10px; padding:12px 14px;">
                    <div style="font-size:11px; font-weight:700; text-transform:uppercase; color:#15803d;">Data Baru</div>
                    <div style="font-size:22px; font-weight:900; color:#15803d;">{{ number_format($summary['create_count'] ?? 0) }}</div>
                </div>
                <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:10px; padding:12px 14px;">
                    <div style="font-size:11px; font-weight:700; text-transform:uppercase; color:#1d4ed8;">Akan Diperbarui</div>
                    <div style="font-size:22px; font-weight:900; color:#1d4ed8;">{{ number_format($summary['update_count'] ?? 0) }}</div>
                </div>
                <div style="background:#fefce8; border:1px solid #fde68a; border-radius:10px; padding:12px 14px;">
                    <div style="font-size:11px; font-weight:700; text-transform:uppercase; color:#a16207;">Dilewati</div>
                    <div style="font-size:22px; font-weight:900; color:#a16207;">{{ number_format($summary['skip_count'] ?? 0) }}</div>
                </div>
                <div style="background:#fff1f2; border:1px solid #fecdd3; border-radius:10px; padding:12px 14px;">
                    <div style="font-size:11px; font-weight:700; text-transform:uppercase; color:#be123c;">Error / Gagal</div>
                    <div style="font-size:22px; font-weight:900; color:#be123c;">{{ number_format($summary['error_count'] ?? 0) }}</div>
                </div>
            </div>

            {{-- TABEL PRATINJAU PER BARIS --}}
            <div style="overflow-x:auto; border:1px solid var(--slate-200); border-radius:10px; max-height:460px;">
                <table class="table" style="width:100%; margin:0; font-size:12.5px;">
                    <thead style="position:sticky; top:0; background:var(--slate-100); z-index:2;">
                        <tr>
                            <th style="width:65px;">Baris</th>
                            <th>NIK</th>
                            <th>Nama Kepala Keluarga</th>
                            <th>Alamat & RT/RW</th>
                            <th>Kecamatan / Kelurahan</th>
                            <th style="width:120px;">Status</th>
                            <th>Keterangan Validasi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rows as $row)
                            @php
                                $status = $row['status'] ?? 'error';
                                $badgeStyle = match($status) {
                                    'create' => 'background:#dcfce7; color:#166534; border:1px solid #86efac;',
                                    'update' => 'background:#dbeafe; color:#1e40af; border:1px solid #93c5fd;',
                                    'skip'   => 'background:#fef3c7; color:#92400e; border:1px solid #fcd34d;',
                                    default  => 'background:#fee2e2; color:#991b1b; border:1px solid #fca5a5;',
                                };
                                $statusLabel = match($status) {
                                    'create' => 'Baru',
                                    'update' => 'Update',
                                    'skip'   => 'Dilewati',
                                    default  => 'Error',
                                };
                            @endphp
                            <tr style="{{ $status === 'error' ? 'background:#fff5f5;' : '' }}">
                                <td style="font-family:monospace; font-weight:700;">#{{ $row['row_number'] }}@if(!empty($row['sheet_name']))<div class="muted" style="font-size:11px; font-weight:400;">{{ $row['sheet_name'] }}</div>@endif</td>
                                <td style="font-family:monospace; font-weight:700;">{{ $row['nik'] ?: '-' }}</td>
                                <td style="font-weight:700;">{{ $row['name'] ?: '-' }}</td>
                                <td>
                                    {{ $row['address'] ?: '-' }}
                                    @if(!empty($row['rt']) || !empty($row['rw']))
                                        <span class="muted">(RT {{ $row['rt'] ?? '-' }} / RW {{ $row['rw'] ?? '-' }})</span>
                                    @endif
                                </td>
                                <td>
                                    <div>{{ $row['village_name'] ?? '-' }}</div>
                                    <div class="muted" style="font-size:11px;">Kec. {{ $row['district_name'] ?? '-' }}</div>
                                </td>
                                <td>
                                    <span class="badge" style="{{ $badgeStyle }} font-size:10.5px; font-weight:800; padding:3px 8px; border-radius:999px;">
                                        {{ $statusLabel }}
                                    </span>
                                </td>
                                <td style="font-size:12px; color:{{ $status === 'error' ? '#b91c1c' : 'var(--slate-600)' }};">
                                    {{ $row['message'] ?? '' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if($readyCount === 0)
                <div class="alert danger" style="margin-top:16px; margin-bottom:0;">
                    <div>Tidak ada baris yang siap disimpan. Perbaiki kesalahan di atas pada file Excel Anda, lalu unggah kembali.</div>
                </div>
            @endif
        </div>
    @endif

    {{-- ============================================================
         FORM UPLOAD FILE EXCEL / CSV & PANDUAN FORMAT
         ============================================================ --}}
    <div style="display:grid; grid-template-columns: 1.25fr 1fr; gap:20px; align-items:start;">
        <div class="card" style="padding:24px;">
            <h3 style="font-size:16px; font-weight:800; color:var(--slate-900); margin:0 0 6px 0; display:flex; align-items:center; gap:8px;">
                Unggah File Excel (.xlsx) atau CSV
            </h3>
            <p class="muted" style="font-size:13px; margin:0 0 18px 0;">
                Sistem akan memeriksa format NIK, kelengkapan alamat, dan kesesuaian nama Kelurahan Kota Cirebon terlebih dahulu sebelum menyimpan.
            </p>

            <form method="POST" action="{{ route('cpbm.import.preview') }}" enctype="multipart/form-data">
                @csrf

                <div style="margin-bottom:18px;">
                    <label for="excel_file" style="display:block; font-size:13px; font-weight:700; color:var(--slate-700); margin-bottom:8px;">
                        Pilih Berkas Spreadsheet <span style="color:#ef4444;">*</span>
                    </label>

                    <label for="excel_file" style="display:block; border:2px dashed var(--slate-300); border-radius:12px; padding:26px 20px; text-align:center; background:var(--slate-50); cursor:pointer;">
                        <div style="font-size:28px; color:#059669; margin-bottom:8px;">
                            </div>
                        <div id="selectedFileLabel" style="font-size:13.5px; font-weight:700; color:var(--slate-800);">
                            Klik untuk memilih file <code>.xlsx</code> atau <code>.csv</code>
                        </div>
                        <div class="muted" style="font-size:12px; margin-top:4px;">
                            Maksimal ukuran file 5 MB
                        </div>
                        <input
                            type="file"
                            id="excel_file"
                            name="excel_file"
                            accept=".xlsx,.csv,.txt"
                            required
                            style="display:none;"
                            onchange="updateSelectedFileName(this)"
                        >
                    </label>
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block; font-size:13px; font-weight:700; color:var(--slate-700); margin-bottom:8px;">
                        Penanganan Jika NIK Sudah Terdaftar di Database
                    </label>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                        <label style="display:flex; align-items:flex-start; gap:8px; padding:12px; border:1px solid var(--slate-200); border-radius:10px; cursor:pointer; background:#f8fafc;">
                            <input type="radio" name="duplicate_mode" value="update" {{ old('duplicate_mode', 'update') === 'update' ? 'checked' : '' }} style="margin-top:3px;">
                            <div>
                                <div style="font-size:13px; font-weight:700; color:var(--slate-900);">Perbarui Data (Update)</div>
                                <div class="muted" style="font-size:11.5px;">Timpa nama, alamat, dan wilayah CPBM lama dengan data baru dari Excel.</div>
                            </div>
                        </label>

                        <label style="display:flex; align-items:flex-start; gap:8px; padding:12px; border:1px solid var(--slate-200); border-radius:10px; cursor:pointer; background:#ffffff;">
                            <input type="radio" name="duplicate_mode" value="skip" {{ old('duplicate_mode') === 'skip' ? 'checked' : '' }} style="margin-top:3px;">
                            <div>
                                <div style="font-size:13px; font-weight:700; color:var(--slate-900);">Lewati (Skip)</div>
                                <div class="muted" style="font-size:11.5px;">Pertahankan data lama, hanya masukkan warga dengan NIK baru.</div>
                            </div>
                        </label>
                    </div>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid var(--slate-200); padding-top:16px;">
                    <a href="{{ route('cpbm.index') }}" class="btn">Batal</a>
                    <button type="submit" class="btn primary" style="font-weight:700;">
                        Pratinjau & Validasi Data
                    </button>
                </div>
            </form>
        </div>

        {{-- PANDUAN KOLOM & WILAYAH --}}
        <div style="display:flex; flex-direction:column; gap:20px;">
            <div class="card" style="padding:20px 22px;">
                <h3 style="font-size:15px; font-weight:800; color:var(--slate-900); margin:0 0 10px 0;">
                    Panduan Kolom Excel
                </h3>
                <ul style="margin:0; padding-left:18px; font-size:12.5px; color:var(--slate-700); line-height:1.7;">
                    <li><strong>Minimal ada nama atau NIK.</strong> File tidak harus sama dengan template: kolom apa pun yang ada akan diimport, yang tidak ada (alamat, kelurahan, dll.) bisa dilengkapi manual setelah import. Nama kolom variasi seperti <code>NIK/KTP</code>, <code>NIK Kepala Keluarga</code>, <code>Nama CPBM</code>, <code>Alamat Domisili</code>, dan <code>Nama Kelurahan</code> dikenali otomatis, begitu juga kolom gabungan <code>RT/RW</code> dan RT/RW yang tertulis di dalam alamat.</li>
                    <li><strong>Opsional:</strong> <code>alamat</code>, <code>kelurahan</code>, <code>rt</code>, <code>rw</code>, <code>kecamatan</code>, <code>no_hp</code>, <code>latitude</code>, <code>longitude</code>, <code>catatan</code>. Kolom ekstra di luar daftar ini diabaikan, baris judul di atas header (kop dinas, judul daftar) boleh tetap ada, semua sheet/tab data di file ikut diimport (sheet rekap tanpa kolom nama/NIK dilewati), dan baris yang datanya belum lengkap tetap diimport dengan tanda &ldquo;perlu dilengkapi manual&rdquo; di pratinjau.</li>
                    <li><strong>Format NIK (16 digit):</strong> Pastikan kolom NIK bertipe <strong>Text</strong> di Excel agar tidak berubah menjadi notasi ilmiah (<code>3.274E+15</code>). Gunakan template <code>.xlsx</code> resmi yang sudah otomatis berformat Text.</li>
                    <li><strong>Kecamatan otomatis:</strong> Jika kolom <code>kecamatan</code> dikosongkan, sistem otomatis mengambil kecamatan induk berdasarkan <code>kelurahan</code>.</li>
                </ul>
            </div>

            <div class="card" style="padding:20px 22px;">
                <h3 style="font-size:15px; font-weight:800; color:var(--slate-900); margin:0 0 10px 0;">
                    Daftar Kelurahan Kota Cirebon ({{ $villages->count() }})
                </h3>
                <div style="max-height:210px; overflow-y:auto; font-size:12px; border:1px solid var(--slate-200); border-radius:8px;">
                    <table class="table" style="width:100%; margin:0;">
                        <thead>
                            <tr>
                                <th>Kode</th>
                                <th>Kelurahan</th>
                                <th>Kecamatan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($villages as $v)
                                <tr>
                                    <td style="font-family:monospace;">{{ $v->code }}</td>
                                    <td style="font-weight:700;">{{ $v->name }}</td>
                                    <td>{{ $v->parent?->name ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    {{-- RIWAYAT IMPORT TERAKHIR --}}
    @if($recentImports->isNotEmpty())
        <div class="card" style="padding:20px 24px; margin-top:24px;">
            <h3 style="font-size:15px; font-weight:800; color:var(--slate-900); margin:0 0 14px 0;">
                Riwayat Import CPBM Terakhir
            </h3>
            <div style="overflow-x:auto;">
                <table class="table" style="width:100%; margin:0; font-size:12.5px;">
                    <thead>
                        <tr>
                            <th>Waktu</th>
                            <th>Nama Berkas</th>
                            <th>Petugas</th>
                            <th>Total</th>
                            <th>Berhasil</th>
                            <th>Gagal</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($recentImports as $imp)
                            <tr>
                                <td>{{ $imp->created_at?->format('d/m/Y H:i') }}</td>
                                <td style="font-weight:700;">{{ $imp->file_name }}</td>
                                <td>{{ $imp->user?->name ?? '-' }}</td>
                                <td>{{ $imp->total_rows }}</td>
                                <td style="color:#15803d; font-weight:700;">{{ $imp->success_rows }}</td>
                                <td style="color:{{ $imp->failed_rows > 0 ? '#b91c1c' : 'var(--slate-500)' }}; font-weight:700;">{{ $imp->failed_rows }}</td>
                                <td>
                                    <span class="badge" style="background:{{ $imp->status === 'completed' ? '#dcfce7' : '#fee2e2' }}; color:{{ $imp->status === 'completed' ? '#166534' : '#991b1b' }}; font-size:10.5px; font-weight:800;">
                                        {{ strtoupper($imp->status) }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @push('scripts')
    <script>
        function updateSelectedFileName(input) {
            const label = document.getElementById('selectedFileLabel');
            if (!label) return;

            if (input.files && input.files.length > 0) {
                const file = input.files[0];
                const sizeKb = Math.max(1, Math.round(file.size / 1024));
                label.textContent = '';
                label.append('File dipilih: ');
                const span = document.createElement('span');
                span.style.color = '#059669';
                span.textContent = file.name;
                label.append(span, ` (${sizeKb} KB)`);
            }
        }
    </script>
    @endpush

</x-app-layout>
