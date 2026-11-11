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

Buka http://localhost:8000. Akun contoh ada di `database/seeders/DatabaseSeeder.php`.

Secara bawaan `ODOO_DRIVER=fake`, jadi aplikasi berjalan tanpa server Odoo. Untuk menyambung ke Odoo staging, isi variabel `ODOO_*` di `.env` dengan user integrasi khusus dan API key-nya, lalu set `ODOO_DRIVER=jsonrpc`.

## Tes

```bash
php artisan test
```

## Dokumen

- [Rencana lapisan input Odoo](docs/rencana-lapisan-input-odoo.md)
- [Prototipe tampilan Obonk](prototype/obonk-app.html)
- [Panduan untuk Claude Code](CLAUDE.md)
