# Inisialisasi proyek Wonder Prince Library

Dokumen ini menjadi konteks awal untuk bekerja di repo `book-shop`. Wonder Prince Library adalah toko buku daring satu toko dengan katalog ready stock dan preorder, dashboard pelanggan, serta panel admin.

> Baca `Init.md` dan `AGENTS.md`. Mulai dengan `$bmad`, lalu pilih workflow BMAD sesuai tugas. Sebelum mengubah kode, tentukan perilaku yang terdampak dan cara mengujinya.

## Akses dan fitur

| Pengguna | Halaman | Fungsi |
| --- | --- | --- |
| Pengunjung | `/`, `/books`, `/track-order` | Beranda Wonder Prince, katalog dan detail buku, pelacakan melalui kode pesanan |
| Pelanggan | `/customer/dashboard/carts`, `/customer/dashboard/carts/checkout` | Keranjang, alamat pengiriman, tarif kurir, voucher, dan checkout dengan saldo |
| Pelanggan | `/customer/dashboard/orders`, `/customer/dashboard/orders/{order}` | Riwayat, detail, pembatalan jika memenuhi syarat, dan pelunasan pesanan impor. Produk yang Dibeli tampil sebagai tabel dengan popup informasi buku. |
| Pelanggan | `/customer/dashboard/wallets` | Saldo, riwayat transaksi, dan pengajuan top-up dengan bukti transfer |
| Admin | `/admin/books`, `/admin/books/import`, `/admin/inventory` | Buku, gambar, impor katalog Excel, serta penyesuaian dan riwayat stok. Modal stok di daftar buku memakai komponen inventori yang sama. |
| Admin | `/admin/orders`, `/admin/orders/import`, `/admin/shipments` | Kelola pesanan dan pengiriman, unggah dan koreksi pesanan historis sebelum menyimpan per kelompok |
| Admin | `/admin/customers`, `/admin/top-ups`, `/admin/wallet-transactions` | Edit email dan password melalui modal, sesuaikan saldo dengan alasan, tinjau bukti top-up, dan lihat riwayat transaksi saldo |

[Rute web](routes/web.php) · [Rute pengaturan akun](routes/settings.php) · [Rute API](routes/api.php)

## Aturan bisnis

- **Akun pelanggan.** Pelanggan yang mendaftar menerima email verifikasi. Jika impor pesanan membuat akun baru, pelanggan masuk dengan password awal bersama, membuka tautan verifikasi, lalu membuat password sendiri sebelum membuka **Pesanan Saya**. Notifikasi verifikasi pelanggan diproses melalui antrean setelah transaksi database selesai. [Konfigurasi Fortify](app/Providers/FortifyServiceProvider.php) · [Notifikasi verifikasi](app/Notifications/VerifyCustomerEmail.php) · [Tes alur akun impor](tests/Feature/Auth/ImportedCustomerPasswordTest.php)
- **Impor pesanan.** Unduh template `.xlsx` dari halaman impor. Satu kode pesanan dapat berisi beberapa baris buku. Status yang diterima adalah `processing`, `delivered`, dan `completed`. Kolom opsional **Saldo Lama** membawa saldo historis dalam rupiah dan dikreditkan satu kali per pelanggan. Pratinjau dan koreksi berlangsung di draf sementara yang terikat ke admin dan sesi. Data pesanan disimpan saat kelompok dikomit. [Template Excel](resources/templates/order-import-template.xlsx) · [Layanan impor](app/Services/Admin/OrderImportService.php)
- **Pelunasan dan top-up.** Pesanan impor `processing` yang perlu dilunasi dibayar dengan saldo wallet. Tagihan mencakup sisa harga buku setelah pembayaran historis dan biaya pengiriman yang dipilih. Transfer manual melalui unggah bukti tetap dipakai untuk pengajuan top-up wallet, dengan persetujuan admin sebelum saldo bertambah. [Layanan pelunasan](app/Services/Customer/OrderSettlementService.php) · [Persetujuan top-up](app/Services/Admin/WalletTopupReviewService.php)
- **Penyesuaian saldo.** Setiap kredit atau debit oleh admin mencatat alasan, admin pelaksana, nominal, serta saldo sebelum dan sesudah perubahan. Debit dibatasi oleh saldo yang tersedia. [Layanan penyesuaian](app/Services/Admin/CustomerWalletAdjustmentService.php)
- **Edit kredensial.** Admin mengonfirmasi password sendiri. Perubahan email memerlukan verifikasi ulang. Perubahan password mencabut sesi lama pelanggan. Pesanan dan saldo tetap terhubung ke ID pelanggan yang sama. [Validasi kredensial](app/Http/Requests/Admin/Customers/UpdateCustomerRequest.php) · [Controller pelanggan](app/Http/Controllers/Admin/CustomerController.php)

## Stack dan peta kode

Laravel 13, Inertia 3, React 19, TypeScript, Tailwind CSS 4, serta komponen berbasis Radix UI. Fortify menangani autentikasi. Wayfinder menghasilkan helper rute TypeScript. OpenSpout membaca Excel. Biteship menangani tarif dan pengiriman, termasuk sinkronisasi melalui webhook. SQLite adalah default di `.env.example` dan digunakan dalam memori untuk tes. [Dependensi PHP](composer.json) · [Dependensi frontend](package.json) · [Konfigurasi tes](phpunit.xml)

| Area | Lokasi |
| --- | --- |
| Bootstrap dan middleware | [bootstrap/app.php](bootstrap/app.php), [app/Http/Middleware](app/Http/Middleware/) |
| HTTP, validasi, dan props Inertia | [app/Http/Controllers](app/Http/Controllers/), [app/Http/Requests](app/Http/Requests/), [app/Http/Resources](app/Http/Resources/) |
| Aturan bisnis dan data | [app/Services](app/Services/), [app/Models](app/Models/), [database/migrations](database/migrations/) |
| Halaman Inertia dan komponen | [resources/js/pages](resources/js/pages/), [resources/js/components](resources/js/components/), [vite.config.ts](vite.config.ts) |
| Tes fitur dan unit | [tests/Feature](tests/Feature/), [tests/Unit](tests/Unit/) |

## Menjalankan proyek di Laragon

Gunakan PHP 8.4 atau 8.5 untuk dependensi pengembangan yang terkunci, Composer 2, serta Node.js 22.18+ pada seri 22 atau 24.11+ pada seri 24. Aktifkan ekstensi PDO sesuai database, `zip` untuk Excel, dan `pdo_sqlite` untuk tes. [Composer lock](composer.lock) · [npm lock](package-lock.json)

Pada checkout baru, salin [.env.example](.env.example) ke `.env`. Gunakan database lokal yang ditujukan untuk pengembangan. Jika memilih SQLite, buat file `database/database.sqlite` bila belum ada. Dari root repo, jalankan perintah berikut.

```powershell
composer install
npm ci
php artisan key:generate
php artisan migrate
php artisan storage:link
```

Jalankan `key:generate` hanya saat menyiapkan `.env` baru. Untuk membuat akun admin lokal, isi `ADMIN_NAME`, `ADMIN_EMAIL`, dan `ADMIN_PASSWORD`, lalu jalankan `php artisan db:seed --class=AdminUserSeeder` pada database lokal. Seeder memperbarui akun dengan email yang sama. [Seeder admin](database/seeders/AdminUserSeeder.php)

Untuk membuka `http://127.0.0.1:8000/`, samakan `APP_URL` dengan URL itu dan jalankan masing-masing perintah dalam terminal terpisah.

```powershell
php artisan serve --host=127.0.0.1 --port=8000
npm run dev
php artisan queue:work
```

`composer dev` menyatukan server Laravel, Vite, dan worker antrean pada konfigurasi repo. Server Laravel memakai port **9000**. Setel `APP_URL` sesuai port yang dipakai. Jika port 8000 membuka aplikasi lain, periksa proses yang memakai port tersebut dan jalankan server dari root `book-shop`. [Skrip Composer](composer.json)

`MAIL_MAILER=log` mencatat email verifikasi di log lokal. Untuk pengiriman nyata, siapkan SMTP, jalankan worker, dan gunakan `APP_URL` yang bisa diakses pelanggan. Pengiriman Biteship memerlukan konfigurasi toko dan `BITESHIP_API_KEY`. Webhook menggunakan `BITESHIP_WEBHOOK_SECRET`. [Environment](.env.example) · [Konfigurasi layanan](config/services.php)

## Pemeriksaan

| Perintah | Cakupan |
| --- | --- |
| `php artisan route:list` | Rute, nama, dan controller yang terdaftar |
| `php artisan test` | Suite Pest/PHPUnit |
| `composer test` | Pint, analisis PHPStan, dan suite tes |
| `npm run check` dan `npm run types:check` | Pemeriksaan frontend dan TypeScript |
| `npm run build` | Build frontend dan regenerasi Wayfinder lewat plugin Vite |
| `php artisan wayfinder:generate --with-form` | Regenerasi manual helper rute setelah perubahan rute |

Untuk perubahan pada saldo, impor, atau stok, periksa jalur sukses, input gagal, izin akses, dan efek pada riwayat. Gunakan perintah migrasi normal pada database yang sudah berisi data. Jalankan `migrate:fresh` hanya pada database sementara yang memang disiapkan untuk direset.

## Referensi dan alur kerja

| Kebutuhan | Referensi |
| --- | --- |
| Instruksi kerja dan navigasi kode | [AGENTS.md](AGENTS.md) |
| Istilah bisnis dan kebutuhan produk | [CONTEXT.md](CONTEXT.md), [prd.md](prd.md) |
| Skema rancangan dan skema terpasang | [db.md](db.md), [migrasi Laravel](database/migrations/) |
| Desain halaman impor pesanan | [DESIGN.md](DESIGN.md) |
| Panduan impor buku | [docs/book-import.md](docs/book-import.md) |
| Spesifikasi fitur | [Konstitusi Spec Kit](.specify/memory/constitution.md), [skill Spec Kit](.agents/skills/) |

Gunakan kode, migrasi, dan tes untuk memverifikasi perilaku saat ini. `prd.md` dan `db.md` memakai nama historis **Buku Order** dan dapat tertinggal dari implementasi. `DESIGN.md` membahas halaman impor pesanan admin.

### Workflow BMAD wajib

BMAD wajib dipakai untuk inisialisasi dan setiap sesi pengembangan Wonder Prince Library. Core Tools dan Method 7.3.0 terpasang untuk Codex. Mulai dari root repo dan periksa status instalasi.

```powershell
npx bmad-method@7.1.0 status
```

Jika BMAD untuk Codex belum tersedia, jalankan installer dan pilih **Codex** serta **BMad Method**.

```powershell
npx bmad-method@7.1.0 install
```

Siapkan `uv` untuk menjalankan skrip BMAD. Buka sesi Codex baru setelah pemasangan skill dan jalankan `bmad setup` jika `status` melaporkan setup belum selesai. Jalankan kembali `status` untuk verifikasi. Gunakan bahasa Indonesia dan simpan artefak kerja di `_bmad-output/`. [Konfigurasi proyek](_bmad/config.toml) · [BMAD Method](https://github.com/bmad-code-org/BMAD-METHOD)

1. Buka `$bmad` untuk memilih workflow yang sesuai dengan cakupan tugas.
2. Telusuri implementasi saat ini dan catat dampak serta kriteria penerimaan sebelum mengubah kode.
3. Gunakan workflow implementasi dan review BMAD yang relevan. Kaitkan hasil pemeriksaan dengan kriteria penerimaan dan perbarui dokumen yang terdampak.

Artefak Spec Kit yang sudah ada tetap menjadi referensi proyek. Jalankan workflow tugas melalui BMAD.

### Prompt sesi lanjutan

```text
$bmad
Baca Init.md dan AGENTS.md. Pilih workflow BMAD sesuai tugas. Gunakan
dokumen produk sebagai konteks dan periksa perilaku aktual lewat kode
dan tes. Laporkan hasil pemeriksaan terhadap kriteria penerimaan.

Tugas: [jelaskan perubahan yang dibutuhkan].
```
