# Rancangan Portal Terpadu DPRKP Kota Cirebon

Menyatukan tiga project magang menjadi satu web:

| Modul | Project | Teknologi saat ini | Path |
| --- | --- | --- | --- |
| RTLH | Teras Rutilahu (CPBM, survei rumah, peta) | Laravel + PostgreSQL/PostGIS | `/rtlh` |
| Pohon | Pemetaan pohon | Dart/Flutter | `/pohon` |
| Saluran | Saluran perumahan | (menunggu konfirmasi) | `/saluran` |

## Prinsip

1. **Satu pintu, bukan satu kode.** Ketiga project tetap terpisah dan
   dikembangkan masing-masing pemiliknya. Yang disatukan adalah alamat web,
   login, master wilayah, dan peta.
2. **Tidak ada rewrite.** Flutter di-build ke web, project lain jalan apa
   adanya. Menggabungkan kode mentah tiga framework berbeda hanya menambah
   risiko konflik menjelang presentasi.
3. **Data spasial satu bahasa.** Semua modul bertukar data peta dalam format
   GeoJSON, database satu server PostgreSQL + PostGIS.

## Arsitektur

```text
                        ┌─────────────────────────────┐
   Browser petugas ───► │ Reverse proxy (Nginx/Caddy) │
                        │  satu domain, satu HTTPS    │
                        └──────┬───────┬───────┬──────┘
                               │       │       │
                    /rtlh ─────┘       │       └───── /saluran
                                  /pohon
                               │       │       │
                        ┌──────▼─┐ ┌───▼────┐ ┌▼─────────┐
                        │Laravel │ │Flutter │ │ Project  │
                        │ RTLH   │ │  Web   │ │ saluran  │
                        └───┬────┘ └───┬────┘ └────┬─────┘
                            │          │           │
                        ┌───▼──────────▼───────────▼────┐
                        │ PostgreSQL + PostGIS          │
                        │ schema: rtlh | pohon | saluran│
                        │ schema bersama: wilayah, user │
                        └───────────────────────────────┘
```

Contoh routing (Caddy, sesuaikan port tiap project):

```caddyfile
dprkp.cirebon.go.id {
    handle_path /pohon* {
        root * /srv/pohon-web
        try_files {path} /index.html
        file_server
    }
    handle_path /saluran* {
        reverse_proxy localhost:8002
    }
    handle {
        reverse_proxy localhost:8000
    }
}
```

Catatan Flutter Web: build dengan base href yang sesuai path-nya,
`flutter build web --base-href /pohon/`, supaya asset tidak 404.

## Login bersama (SSO sederhana)

- Laravel RTLH menjadi penyedia identitas: tabel `users` + role
  (`admin`, `surveyor`, `viewer`, ditambah role per modul bila perlu,
  mis. `petugas-pohon`, `petugas-saluran`).
- Modul lain tidak membuat login sendiri. Setelah login di portal, modul
  menerima token (Laravel Sanctum) dan memvalidasinya ke endpoint
  `GET /api/me` milik RTLH.
- Untuk Flutter: simpan token setelah login, kirim sebagai
  `Authorization: Bearer <token>` ke API modulnya.
- Halaman portal (`/`) menampilkan tiga kartu modul; kartu yang tidak
  sesuai role user disembunyikan/dinonaktifkan.

## Master wilayah bersama

- Kecamatan dan kelurahan Kota Cirebon hanya ada satu sumber: tabel
  `regions` yang sudah ada di project RTLH (5 kecamatan, 22 kelurahan).
- Modul pohon dan saluran menyimpan `region_id` yang mengacu ke tabel itu,
  bukan teks bebas nama kelurahan. Ini mencegah ejaan kelurahan berbeda
  antar modul.
- Endpoint bersama: `GET /api/wilayah/kecamatan` dan
  `GET /api/wilayah/kelurahan?district_id=...`.

## Satu peta, tiga layer

Nilai utama penggabungan. Peta portal memuat layer dari ketiga modul:

| Layer | Geometri | Sumber data |
| --- | --- | --- |
| Rumah RTLH | Titik | `GET /api/layer/rtlh.geojson` |
| Pohon | Titik | `GET /api/layer/pohon.geojson` |
| Saluran | Garis (LineString) | `GET /api/layer/saluran.geojson` |

Kontrak GeoJSON tiap fitur minimal berisi `id`, `nama`, `kelurahan`,
`kecamatan`, dan `status`. Setiap modul bebas menambah properti sendiri.
Filter per kecamatan/kelurahan berlaku untuk semua layer sekaligus.

## Database

Satu server PostgreSQL + PostGIS, schema dipisah per modul agar migration
tiap project tidak saling mengganggu:

- `public` — users, regions (bersama)
- `rtlh` — cpbms, houses, imports, audit_logs
- `pohon` — trees, tree_surveys
- `saluran` — channels, channel_segments, inspections

Bila project pohon/saluran saat ini memakai database lain (mis. Firebase
atau MySQL), tahap pertama cukup API-nya yang diseragamkan; migrasi database
menyusul setelah presentasi bila dinas menginginkan.

## Rencana pengerjaan bertahap

**Tahap 1 — Portal (1–2 hari)**
Halaman utama berisi tiga kartu modul + login bersama. Reverse proxy
menjalankan ketiganya dalam satu alamat. Ini sudah cukup untuk demo.

**Tahap 2 — Master wilayah (2–3 hari)**
Endpoint wilayah bersama; modul pohon dan saluran mengganti teks kelurahan
bebas menjadi `region_id`.

**Tahap 3 — Peta terpadu (3–5 hari)**
Endpoint GeoJSON per modul, halaman peta portal dengan toggle layer dan
filter wilayah bersama.

**Tahap 4 — Rapikan operasional**
Docker Compose satu perintah untuk menjalankan semua layanan, backup
database terjadwal, dan panduan deploy untuk server dinas.

## Pembagian tugas

| Orang | Tanggung jawab |
| --- | --- |
| Pemilik RTLH | Portal, login bersama, master wilayah, peta terpadu, reverse proxy |
| Pemilik pohon | Build Flutter Web, endpoint GeoJSON pohon, pakai `region_id` |
| Pemilik saluran | Endpoint GeoJSON saluran (garis), pakai `region_id` |

## Risiko dan mitigasi

- **Path asset Flutter 404** → build dengan `--base-href /pohon/` dan uji
  di reverse proxy, bukan hanya `flutter run`.
- **Login dobel membingungkan user** → satu halaman login di portal,
  modul lain tidak menampilkan form login sendiri.
- **Data kelurahan tidak konsisten** → wajib `region_id`, teks bebas hanya
  untuk alamat jalan.
- **Waktu presentasi mepet** → Tahap 1 saja sudah terlihat sebagai satu
  sistem; tahap berikutnya bonus.

## Keputusan yang masih dibutuhkan

1. Framework dan database project saluran.
2. Backend project pohon saat ini (Firebase, API sendiri, atau lokal).
3. Target akhir: presentasi magang saja, atau deploy di server dinas.
4. Nama domain/alamat resmi bila sudah ada dari dinas.
