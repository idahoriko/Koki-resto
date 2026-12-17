# KOKI Resto produksi

Server live untuk uji coba Desember 2026 dan seterusnya: satu VPS baru (terpisah dari staging) berisi tiga project Docker.

| Project | Folder di server | Isi |
|---|---|---|
| `koki-proxy` | `/opt/koki-proxy` | Caddy: HTTPS (Let's Encrypt) untuk aplikasi dan Odoo |
| `koki-odoo` | `/opt/koki-odoo` | Odoo 20 + PostgreSQL-nya. Database `koki`, tanpa data uji |
| `koki-app` | `/opt/koki-resto` | Aplikasi ini: web, worker antrean, penjadwal, PostgreSQL-nya |

Jadwal uji coba (keputusan 14 Des 2026):

| Tanggal | Outlet |
|---|---|
| 16 Des | Obonk Solo |
| 22 Des | Obonk Buaran, Obonk Jatiwaringin, Bebek H. Slamet Buaran, Bebek H. Slamet Jatiwaringin |
| 24 Des | Bebek H. Slamet Kartini (di lapangan disebut Bebek Cirebon) |
| 27 Des | Obonk Bali |

**Lingkup uji coba: hanya pesan lewat QR di meja.** Tamu memindai QR meja, pelayan mengonfirmasi di service station, dapur dan bar melihat pesanan di layarnya, dan kasir menyalin dari Rekap kasir ke kasir Odoo 12. Di luar uji coba: QR Take Away dan QR ojol, serta input stok (waste, terima barang, hitung stok, minta barang). Menu stok tetap tampil di HP dan tablet staf tetapi daftarnya kosong, karena bahan belum diimpor ke Odoo 20 produksi.

Selama Desember Odoo 20 produksi hanya menjadi sumber menu, harga, dan meja. Obonk Solo pindah kasir ke Odoo 20 pada 1 Januari 2027.

**Produksi dibangun bersih, tidak disalin dari staging.** Staging penuh transaksi uji. Akibatnya id Odoo berbeda, jadi database aplikasi juga baru: staf mendapat PIN baru, perangkat dipasang ulang, dan kartu QR dicetak dari alamat produksi.

## Yang berbeda dari staging

- Proxy sendiri (Caddy), karena server ini tidak punya Traefik milik project lain.
- Odoo berjalan dengan worker; pembaruan langsung (websocket) di port 8072, diteruskan proxy dari `/websocket`.
- Image Odoo dikunci ke build yang sama dengan staging (`ODOO_IMAGE`). Memperbarui Odoo = mengganti nilai itu dengan sengaja setelah diuji di staging.
- Password dibuat di server oleh `pasang-server.sh` dan tidak pernah keluar dari server.
- Cadangan harian otomatis (03.30 WIB).
- Log container dibatasi 5 × 20 MB.

## Sekali di awal

Urutannya penting. Perintah dijalankan dari laptop, di folder project, dengan semua perubahan sudah di-commit.

### 1. Server dan DNS

1. VPS Ubuntu 24.04 dengan Docker. 16 GB RAM disarankan; di bawah 12 GB Odoo otomatis memakai profil kecil (2 worker).
2. Pasang kunci SSH laptop di hPanel, lalu cek: `ssh root@<ip> docker compose version`. `pasang-server.sh` mematikan login SSH dengan password (`ssh-hanya-kunci.sh`): bot mencobanya terus-menerus (±870 kali sehari di server ini). Setelah itu hanya kunci yang bisa masuk; kunci hilang = masuk lewat terminal browser di hPanel.
3. Dua record DNS `A` ke IP server: satu untuk aplikasi, satu untuk Odoo. Tunggu sampai `dig +short <nama>` membalas IP itu: proxy langsung meminta sertifikat saat mulai, dan Let's Encrypt membatasi percobaan gagal.
4. Di firewall hPanel buka hanya port 22, 80, dan 443. PostgreSQL dan Odoo tidak membuka port ke luar.
5. Nyalakan cadangan server dari penyedia (snapshot/backup mingguan atau harian).

### 2. Proxy dan Odoo

```bash
APP_HOST=<host aplikasi> ODOO_HOST=<host odoo> deploy/produksi/pasang-server.sh root@<ip>
```

Beberapa menit: database `koki` dibuat, modul dipasang (`stock`, `purchase`, `mrp`, `account`, `l10n_id`, `point_of_sale`, `pos_restaurant`), PT Koki dengan bagan akun Indonesia, dan akun Odoo hanya lewat undangan (halaman daftar `/web/signup` tertutup). Selesai bila `koki-odoo-siapkan` dan `koki-odoo-modul` berstatus `Exited (0)` dan `koki-odoo` `Up`. Bila gagal: `ssh root@<ip> 'cd /opt/koki-odoo && docker compose logs koki-odoo-modul | tail -50'`.

Cek: `https://<host odoo>` menampilkan halaman masuk. User `admin`, password = `ODOO_ADMIN_PASSWORD` di `/opt/koki-odoo/.env` (baca di server; jangan disalin ke chat atau git). Setelah masuk, ganti password admin dan aktifkan verifikasi dua langkah.

### 3. Perusahaan, user integrasi, dan kasir Obonk Solo

Setiap skrip punya uji kering: jalankan dulu tanpa `JALANKAN=1`, baca hasilnya, lalu jalankan dengan `JALANKAN=1`. Di bawah ini `O` singkatan untuk:

```bash
O() { ssh root@<ip> "docker exec -i $1 koki-odoo odoo shell -d koki --no-http" < "$2"; }
```

```bash
O "-e JALANKAN=1" deploy/produksi/odoo/perusahaan.py
O "-e JALANKAN=1 -e BUAT_KEY=1" deploy/produksi/odoo/user-integrasi.py
```

`user-integrasi.py` menampilkan `ODOO_API_KEY=...` **sekali**. Tempelkan ke `/opt/koki-resto/.env` di server (baris `ODOO_API_KEY=`). Key berlaku 90 hari: catat tanggal habisnya.

```bash
O "-e PERUSAHAAN='OBONK SOLO' -e JUMLAH=45 -e JALANKAN=1" deploy/produksi/odoo/kasir-outlet.py
O "-e JALANKAN=1" deploy/odoo-staging/susun-meja.py
{ printf 'MENU_JSON = r"""'; cat database/data/menu-obonk-solo-2025.json; printf '"""\n'; cat deploy/odoo-staging/menu-solo.py; } \
  | ssh root@<ip> 'docker exec -i koki-odoo odoo shell -d koki --no-http'
```

`menu-solo.py` menulis 19 kategori dan 97 menu Obonk Solo + Senyawa dengan harga e-menu 2025. Keputusan back office yang masih terbuka di Excel banding (Kematangan, saus Salmon, Rib Lokal, menu Senyawa) diubah sesudahnya lewat halaman Menu aplikasi atau dengan memperbarui JSON dan menjalankan skrip lagi.

### 4. Aplikasi

```bash
deploy/produksi/deploy.sh root@<ip>
```

Lalu di server (`cd /opt/koki-resto/src/deploy/produksi/app`). Pakai `docker compose exec`, bukan `run`:

```bash
docker compose exec koki-app php artisan koki:siapkan --email=<email back office> --nama="<nama>"
docker compose exec koki-app php artisan odoo:sinkron-outlet
docker compose exec koki-app php artisan odoo:sinkron-menu
docker compose exec koki-app php artisan koki:foto-menu
```

`koki:siapkan` menampilkan password sementara sekali. `odoo:sinkron-outlet` harus `OK` untuk ketujuh outlet. `odoo:sinkron-menu` memberi peringatan untuk outlet yang belum punya kasir; itu wajar sampai kasirnya dibuat.

**Jangan pernah** menjalankan `db:seed` atau `migrate:fresh` di server.

### 5. Obonk Solo di back office (sebelum 16 Des)

Masuk ke `https://<host aplikasi>`:

1. **Meja & QR**, outlet Obonk Solo:
   - matikan "Kirim tagihan ke kasir Odoo" (kasir masih Odoo 12, pesanan disalin dari Rekap kasir);
   - isi lokasi outlet;
   - QR Take Away dan QR ojol tidak dibuat selama uji coba;
   - nyalakan pesan lewat QR **terakhir**, setelah perangkat dan staf siap.
2. **Menu**: arahkan kategori Senyawa ke layar barista/pastry; periksa harga dan pilihan.
3. **Staf**: tambah staf Solo dan Senyawa (PIN baru, tampil sekali).
4. **Perangkat**: daftarkan tablet service station, layar dapur, bar, barista, pastry, dan kasir; pasang lewat `https://<host aplikasi>/staf/pasang`.
5. **Cetak kartu QR** 45 meja dari Meja & QR. Kartu dari staging tidak berlaku di sini.
6. Uji satu pesanan dari meja sampai Rekap kasir sebelum tamu sungguhan.

### 6. Outlet berikutnya (22, 24, dan 27 Des)

Per outlet, setelah menu dan jumlah mejanya diputuskan:

```bash
O "-e PERUSAHAAN='OBONK BUARAN' -e JUMLAH=<meja> -e JALANKAN=1" deploy/produksi/odoo/kasir-outlet.py
O "-e JALANKAN=1" deploy/odoo-staging/susun-meja.py
```

Nama perusahaan: `OBONK BUARAN`, `OBONK JATIWARINGIN`, `BEBEK H.SLAMET BUARAN`, `BEBEK H.SLAMET JATIWARINGIN` (22 Des), `BEBEK H.SLAMET KARTINI` (24 Des, Bebek Cirebon), `OBONK BALI` (27 Des). Lalu menu outlet itu (skrip menu per outlet belum ada; `menu-solo.py` hanya untuk Solo), `odoo:sinkron-menu`, dan langkah 5 untuk outlet itu.

Belum ada untuk tanggal-tanggal ini: menu dan daftar harga keenam outlet di Odoo 20, jumlah mejanya, dan tampilan halaman tamu Bebek H. Slamet (sementara warna KOKI).

## Sebelum 1 Januari 2027 (kasir Solo pindah ke Odoo 20)

Tidak dibutuhkan untuk uji coba pesan QR Desember, tetapi wajib sebelum Odoo 20 menjadi buku resmi Obonk Solo (lihat "Alur keuangan dan peralihan Obonk Solo" dan "Laporan keuangan dan tahapan sesudah 1 Januari" di `docs/rencana-lapisan-input-odoo.md`).

Cek keadaan kapan saja, hanya baca (`BELUM` = harus beres sebelum kasir outlet itu dipakai, `catatan` = periksa):

```bash
O "-e PERUSAHAAN='OBONK SOLO'" deploy/produksi/odoo/cek-kesiapan.py
```

| # | Langkah | Oleh | Status |
|---|---|---|---|
| 1 | `deploy/produksi/odoo/akuntansi.py`: akun 21230010 Hutang PB1 di pajak "PB1 10%" dan grup pajak "PB1" di struk. Kode dan nama boleh diganti finance di Odoo | dev | Sudah, 17 Des |
| 2 | `deploy/odoo-staging/penilaian-perpetual.py` untuk OBONK SOLO (perpetual AVCO, akun 51000020 di lokasi Scrap, 51000030 di Inventory adjustment). Jalankan lagi setelah impor bahan: kategori yang punya pengaturan sendiri dilaporkan | dev | Sudah, 17 Des |
| 3 | Modul tampilan kasir `resto_bridge` dan `logo-obonk.py` (logo di empat perusahaan Obonk) | dev | Sudah, 17 Des |
| 4 | User Odoo lewat undangan: finance (Accounting: Accountant/Administrator, "Show Full Accounting Features") dan kasir Solo (Point of Sale: User, perusahaan OBONK SOLO saja). Verifikasi dua langkah untuk admin dan finance | back office | Belum |
| 5 | Metode bayar Solo selain Tunai, QRIS, dan Akun Saldo: EDC kartu, transfer, ojol (lihat keputusan finance di dokumen rencana) | finance, lalu dev | Belum diputuskan |
| 6 | Impor data induk dengan keputusan final back office: `php artisan odoo:impor-data-induk` | back office, lalu dev | Menunggu Excel keputusan |
| 7 | PO untuk kiriman mulai 1 Januari dibuat di Odoo 20 (kiriman sampai 31 Desember tetap Odoo 12) | purchasing | Belum (butuh 6) |
| 8 | 31 Desember setelah tutup: `penilaian-perpetual.py` dengan `SALDO_AWAL=1`, hitung stok awal di aplikasi, disetujui, lalu `penilaian-perpetual.py` lagi tanpa `SALDO_AWAL` | outlet, back office, dev | 31 Des |
| 9 | Saldo awal 1 Januari (jurnal MISC per cabang): modal kas kasir, saldo bank/QRIS, hutang supplier terbuka di Odoo 12, saldo Akun Saldo pelanggan | finance | 1 Jan |
| 10 | Nyalakan "Kirim tagihan ke kasir Odoo" Obonk Solo di Meja & QR; kasir membuka sesi Odoo 20; kasir Odoo 12 Solo berhenti dipakai | back office, kasir | 1 Jan |
| 11 | Tutup sesi kasir pertama: finance memeriksa jurnalnya (penjualan, Hutang PB1, Tunai, QRIS) | finance | 1–2 Jan |

Posisi fiskal "Tanpa PB1" hanya untuk staging; `cek-kesiapan.py` menandainya bila terpasang di kasir produksi.

Outlet lain mengikuti urutan yang sama saat kasirnya pindah ke Odoo 20 (langkah 2 dengan `PERUSAHAAN`, 4–11). Outlet yang harganya sudah termasuk PB1 (Obonk Buaran, Obonk Jatiwaringin, Bebek Jatiwaringin, Bebek Kartini) butuh pajak PB1 "termasuk harga" lebih dulu, supaya harga tidak menjadi x.000,01; `akuntansi.py` memasang Hutang PB1 di setiap pajak "PB1 ..." bertarif > 0.

## Deploy berikutnya

`deploy/produksi/deploy.sh root@<ip>`, setelah commit yang sama berjalan baik di staging, dan di luar jam ramai: layar outlet dan HP tamu kehilangan server sekitar satu menit (layar menampilkan "Tidak tersambung" lalu pulih sendiri). Kembali ke commit lama: `deploy/produksi/deploy.sh root@<ip> <commit>` (migrasi tidak dibatalkan otomatis). Deploy baru selesai bila keempat wadah jalan dan sehat (`deploy/app-staging/mulai-wadah.sh` mengulang `docker compose up` dan memulihkan nama wadah `<id>_koki-app`); bila tetap gagal, ia berhenti dengan "GAGAL: …" dan `docker compose ps -a`: jalankan `docker compose up -d` di folder compose server, lalu periksa `docker compose ps`.

Perubahan compose proxy/Odoo atau modul `resto_bridge`: `deploy/produksi/pasang-server.sh root@<ip>` (tanpa `APP_HOST`/`ODOO_HOST`). `pasang-server.sh` hanya menyalin modul; memperbarui modul yang sudah terpasang: `ssh root@<ip> 'docker exec koki-odoo odoo -d koki -u resto_bridge --workers=0 --no-http --stop-after-init && docker restart koki-odoo'`. Bila konfigurasi Odoo berubah, Odoo dimulai ulang; lakukan di luar jam kasir.

## Cadangan dan pemulihan

`koki-cadangan` (timer systemd `koki-cadangan`, 03.30 WIB) menyimpan ke `/var/backups/koki/<tanggal-jam>/`:

| File | Isi |
|---|---|
| `odoo-koki.dump` | Database Odoo (`pg_dump -Fc`) |
| `odoo-filestore.tgz` | Lampiran Odoo (foto surat jalan, foto waste) |
| `app.dump` | Database aplikasi |
| `app-foto.tgz` | Foto privat dan foto menu aplikasi |

Disimpan 14 hari. Cek: `systemctl list-timers koki-cadangan.timer`, `journalctl -u koki-cadangan -n 50`, dan jalankan `koki-cadangan` sekali dengan tangan setelah langkah 4. Cadangan ini ada di server yang sama: salin satu folder ke tempat lain secara berkala (`scp -r root@<ip>:/var/backups/koki/<folder> .`; berisi data bisnis, jangan di-commit) dan biarkan cadangan server dari penyedia menyala.

Memulihkan database aplikasi (hentikan web, worker, dan penjadwal dulu):

```bash
cd /opt/koki-resto/src/deploy/produksi/app && docker compose stop koki-app koki-app-queue koki-app-scheduler
docker exec -i koki-app-db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists' < /var/backups/koki/<folder>/app.dump
docker compose start koki-app koki-app-queue koki-app-scheduler
```

Memulihkan Odoo: hentikan `koki-odoo`, `pg_restore --clean --if-exists -U odoo -d koki` di `koki-odoo-db`, ekstrak `odoo-filestore.tgz` ke `/var/lib/odoo` di container, lalu jalankan lagi. Aplikasi dan Odoo harus dipulihkan ke waktu yang sama, atau input yang terkirim di antaranya dikirim ulang (writer idempoten) atau hilang dari Odoo.

## Operasional

- Log aplikasi: `cd /opt/koki-resto/src/deploy/produksi/app && docker compose logs -f koki-app koki-app-queue koki-app-scheduler`.
- Log Odoo: `cd /opt/koki-odoo && docker compose logs -f koki-odoo`. Log proxy: `cd /opt/koki-proxy && docker compose logs -f`.
- Mengubah `.env` aplikasi (mis. rotasi API key Odoo): `docker compose up -d --force-recreate` di folder aplikasi.
- Rotasi API key integrasi sebelum 90 hari: `user-integrasi.py` dengan `BUAT_KEY=1`.
- Input yang gagal terkirim ke Odoo tampil di beranda back office ("Perlu perhatian") dengan Kirim ulang.

## Status verifikasi (14 Des 2026)

Diperbarui 17 Des 2026: server produksi terpasang 15 Des dan dipakai uji coba pesan QR. Di Odoo produksi sudah dijalankan `akuntansi.py`, `penilaian-perpetual.py` (OBONK SOLO), `resto_bridge`, dan `logo-obonk.py`; sisanya lihat "Sebelum 1 Januari 2027". Catatan di bawah ini keadaan sebelum server dipasang.

- `perusahaan.py`, `user-integrasi.py` (termasuk pembuatan API key), dan `kasir-outlet.py` (kasir baru untuk OBONK BALI dan BEBEK H.SLAMET BUARAN, kasir yang sudah ada untuk OBONK SOLO) diuji kering di Odoo 20 staging: berjalan, lalu dibatalkan.
- Ketiga berkas compose diuraikan dengan `docker compose config` (isi `odoo.conf` dan Caddyfile terisi benar).
- **Belum pernah dijalankan**: `pasang-server.sh`, proxy Caddy, Odoo dengan worker, job pembuatan database dengan modul kasir, dan `cadangan.sh`. Jalan pertama di server baru adalah uji sesungguhnya; server itu belum dipakai siapa pun, jadi kegagalan di sana tidak merugikan. Sisakan waktu untuk itu sebelum 16 Des.
