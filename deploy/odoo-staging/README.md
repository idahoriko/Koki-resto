# Odoo staging (F0)

Odoo 20 Community untuk menguji empat panggilan inti F0. Berjalan sebagai project Docker `koki-odoo` di VPS Hostinger yang sama dengan n8n, memakai Traefik milik project `n8n` untuk HTTPS.

**Bukan produksi.** Odoo produksi (7 outlet + POS) nanti di VPS terpisah.

## Sebelum deploy

1. Tambahkan record DNS di akun Hostinger pemilik `obonksteak.id`:
   `A  odoo-staging  187.124.139.69`
2. Isi Environment project dari `.env.example`. File `.env` lokal (diabaikan git) berisi nilai yang dipakai.

## Isi project

| Container | Fungsi |
|---|---|
| `koki-odoo-db` | PostgreSQL 16, hanya network internal, RAM maks 512 MB |
| `koki-odoo-siapkan` | Sekali jalan: buat database `koki_staging`, pasang `base`, ganti password admin. Status `exited` itu normal |
| `koki-odoo` | Odoo 20 di `https://odoo-staging.obonksteak.id`, RAM maks 1,2 GB, mode thread |

Pengamanan: database manager mati (`list_db = False`), hanya database `koki_staging` yang dilayani, PostgreSQL tidak membuka port, password tidak ada di file compose.

## Login pertama

User `admin`, password = `ODOO_ADMIN_PASSWORD`. Setelah masuk: ganti login admin ke email, aktifkan bahasa Indonesia, lalu buat user integrasi khusus untuk aplikasi KOKI Resto beserta API key-nya.

## Catatan Odoo 20 (ditemukan saat deploy 14 Nov 2026)

- Odoo 20 bawaannya hanya mendengarkan `127.0.0.1`. Tanpa `http_interface = 0.0.0.0`, Traefik membalas 502.
- `ir.config_parameter.set_param` sudah tidak ada; pakai `set_str` / `set_int` / `set_bool` (dan `get_str` dst.). Penting untuk kode yang membaca atau menulis parameter sistem.
- Data demo tidak dipasang secara bawaan (`--with-demo` harus diminta).
- Dengan `list_db = False`, layanan RPC `db` hilang sama sekali dan `/web/database/*` membalas 403. Endpoint `/jsonrpc` untuk `common` dan `object` tetap jalan.

## Hasil verifikasi

- HTTPS valid (Let's Encrypt), HTTP dialihkan ke HTTPS.
- `/web/database/create|drop|backup` membalas 403; RPC `db.list` / `db.drop` ditolak.
- Login `admin` / `admin` gagal; login dengan `ODOO_ADMIN_PASSWORD` berhasil.
