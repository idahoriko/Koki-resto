# KOKI Resto

Lapisan input untuk Odoo bagi outlet dan back office PT Koki. Staf mencatat terima barang, waste, hitung stok, dan permintaan barang dari HP atau tablet. Back office menyetujui dan mengelola tagihan, resep, dan harga. Semua data akhirnya menjadi dokumen standar di Odoo.

## Menjalankan di komputer lokal

Butuh PHP 8.2+, Composer, dan Node 20+.

```bash
composer install
npm install
cp .env.example .env && php artisan key:generate   # lewati jika .env sudah ada
php artisan migrate:fresh --seed
composer run dev
```

Buka http://localhost:8000. Akun contoh ada di `database/seeders/DatabaseSeeder.php` (hanya untuk lokal; tidak ada pendaftaran akun lewat web).

Secara bawaan `ODOO_DRIVER=fake`, jadi aplikasi berjalan tanpa server Odoo. Untuk menyambung ke Odoo staging (Odoo 20, lihat `deploy/odoo-staging`), set `ODOO_DRIVER=json2` lalu isi `ODOO_URL`, `ODOO_DATABASE`, dan `ODOO_API_KEY` milik user integrasi khusus. Cek sambungan dengan `php artisan odoo:uji-f0`.

Daftar kiriman yang ditunggu tiap outlet disalin dari Odoo dengan `php artisan odoo:sinkron-penerimaan`, daftar supplier untuk persetujuan minta barang dengan `php artisan odoo:sinkron-supplier`, dan produk (satuan dan biaya per outlet) dengan `php artisan odoo:sinkron-produk`. Di server, container penjadwal memperbarui kiriman tiap 5 menit, serta supplier dan produk tiap jam.

## Deploy staging

Lihat `deploy/app-staging/README.md`: project Docker di VPS yang sama dengan Odoo staging, di-deploy dari satu commit dengan `deploy/app-staging/deploy.sh`. Akun dan staf di server dibuat dengan `php artisan koki:siapkan` dan `php artisan koki:staf` (password dan PIN acak, ditampilkan sekali), bukan seeder.

## Data dari Odoo 12 lama

Isi `ODOO12_*` di `.env` dengan user hanya-baca Odoo 12, lalu:

```bash
php artisan odoo12:ekspor --cek                                   # cek hak baca per jenis data
php artisan odoo12:ekspor                                         # CSV ke storage/app/private/odoo12/<waktu>
python3 tools/odoo12/buat_rekomendasi.py storage/app/private/odoo12/<waktu>   # Excel untuk back office
```

Hasilnya berisi data bisnis dan sengaja diabaikan git.

## Tes

```bash
php artisan test
```

## Dokumen

- [Rencana lapisan input Odoo](docs/rencana-lapisan-input-odoo.md)
- [Prototipe tampilan Obonk](prototype/obonk-app.html)
- [Panduan untuk Claude Code](CLAUDE.md)
