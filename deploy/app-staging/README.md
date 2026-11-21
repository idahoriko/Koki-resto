# KOKI Resto staging

Aplikasi KOKI Resto untuk pilot, sebagai project Docker `koki-app` di VPS Hostinger yang sama dengan Odoo staging (`deploy/odoo-staging`), memakai Traefik milik project `n8n` untuk HTTPS. Alamat usulan: `https://resto-staging.obonksteak.id` (ganti `APP_HOST` dan `APP_URL` bila memakai nama lain).

**Bukan produksi.** Aplikasi ini menulis ke Odoo **staging**.

## Isi project

| Container | Fungsi |
|---|---|
| `koki-app-db` | PostgreSQL 16 milik aplikasi (terpisah dari database Odoo), hanya network internal, RAM maks 256 MB |
| `koki-app` | Web (nginx + PHP-FPM 8.5, image `serversideup/php`). Saat start menjalankan migrasi dan cache Laravel (`AUTORUN_ENABLED`), lalu dilayani Traefik di port 8080. Health check `/up`. RAM maks 384 MB |
| `koki-app-queue` | Worker antrean: mengirim input ke Odoo dengan retry. Job boleh berjalan sampai 4 menit (`--timeout=240`; `DB_QUEUE_RETRY_AFTER=300`). RAM maks 256 MB |
| `koki-app-scheduler` | `schedule:work`: sinkron penerimaan tiap 5 menit, produk dan supplier tiap jam. Harus satu saja. RAM maks 192 MB |

Volume `koki_app_storage` (foto surat jalan, privat) dipakai bersama web dan worker, karena worker melampirkan foto ke Odoo. Volume `koki_app_db` berisi database.

Image di-build **di VPS** dari satu commit (`deploy.sh` mengirim `git archive`), jadi tidak perlu registry atau GitHub. Yang tidak ikut terkirim: `.env`, ekspor Odoo 12, database SQLite lokal, foto lokal.

## Sekali di awal

1. **DNS**: di akun Hostinger pemilik `obonksteak.id`, tambahkan `A  resto-staging  187.124.139.69`.
2. **SSH**: pasang kunci SSH laptop di hPanel (VPS → SSH keys), lalu cek `ssh root@187.124.139.69 docker ps`.
3. **File `.env` di VPS** (hanya di server, tidak pernah di git):

   ```bash
   ssh root@187.124.139.69 'mkdir -p /opt/koki-resto && touch /opt/koki-resto/.env && chmod 600 /opt/koki-resto/.env'
   ```

   Isi dari `deploy/app-staging/.env.example`. Nilai rahasia dibuat di server:
   `APP_KEY` = `echo "base64:$(openssl rand -base64 32)"`, `DB_PASSWORD` = `openssl rand -hex 24`, `ODOO_API_KEY` = API key user integrasi Odoo staging.
4. **Deploy pertama** dari laptop (folder project, semua perubahan sudah di-commit):

   ```bash
   deploy/app-staging/deploy.sh root@187.124.139.69
   ```

5. **Data awal**, di VPS (`cd /opt/koki-resto/src/deploy/app-staging`). Pakai `docker compose exec`, bukan `run`: container sekali jalan ikut menjalankan migrasi otomatis.

   ```bash
   docker compose exec koki-app php artisan koki:siapkan --email=<email back office> --nama="<nama>"
   docker compose exec koki-app php artisan odoo:sinkron-outlet
   docker compose exec koki-app php artisan odoo:sinkron-produk
   docker compose exec koki-app php artisan odoo:sinkron-supplier
   docker compose exec koki-app php artisan odoo:sinkron-penerimaan
   docker compose exec koki-app php artisan koki:staf "Obonk Solo" "<nama staf>" --peran=kitchen
   ```

   `koki:siapkan` menampilkan password sementara sekali; ganti lewat Settings setelah masuk. `koki:staf` menampilkan PIN 4 digit sekali (peran: `kitchen`, `warehouse`, `bar`, `service`, `lead`; `--pin-baru` untuk mengganti PIN). Akun back office lain: `koki:siapkan --email=... --peran=back_office`.
6. **Perangkat**: back office membuka `/perangkat`, mendaftarkan tablet atau HP, membuat kode pemasangan, lalu perangkat membuka `https://<APP_HOST>/staf/pasang`.

**Jangan pernah** menjalankan `db:seed` atau `migrate:fresh` di server: seeder berisi password dan PIN contoh yang diketahui umum. Pendaftaran akun lewat web sengaja tidak ada.

## Deploy berikutnya

`deploy/app-staging/deploy.sh root@187.124.139.69`. Migrasi berjalan otomatis saat `koki-app` start. Kembali ke commit lama: `deploy.sh root@187.124.139.69 <commit>` (migrasi **tidak** dibatalkan otomatis; cek dulu bila commit baru menambah migrasi). Kode sebelumnya disimpan di `/opt/koki-resto/src.prev`.

## Operasional

- Log: `docker compose logs -f koki-app koki-app-queue koki-app-scheduler`.
- Input yang gagal terkirim ke Odoo setelah semua percobaan: `docker compose exec koki-app php artisan queue:failed`, kirim ulang dengan `queue:retry all` setelah penyebabnya dibereskan (writer idempoten, jadi tidak membuat dokumen ganda).
- Mengubah `.env` (mis. rotasi API key Odoo, maksimal 3 bulan): `docker compose up -d --force-recreate`.
- Cadangan database: `docker compose exec koki-app-db sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' > koki-resto-$(date +%F).sql`. Foto ada di volume `koki-app_koki_app_storage`.
- Total batas RAM stack ini sekitar 1,1 GB, di samping Odoo staging (sekitar 1,7 GB) dan n8n.

## Status verifikasi (21 Nov 2026)

- Seluruh tes lulus di SQLite dan di **PostgreSQL 16** (database yang sama dengan staging).
- Langkah build image ditiru dengan PHP 8.5 tanpa paket dev: dependensi produksi, migrasi, `php artisan optimize`, daftar rute, jadwal, dan perintah `koki:*` berjalan.
- **Belum pernah di-build sebagai image Docker** (laptop pengembang tidak punya Docker). Build pertama di VPS adalah uji sesungguhnya; bila gagal, lihat keluaran `docker compose build`.
