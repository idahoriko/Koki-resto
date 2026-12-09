# Odoo staging (F0)

Odoo 20 Community untuk menguji empat panggilan inti F0. Berjalan sebagai project Docker `koki-odoo` di VPS Hostinger yang sama dengan n8n, memakai Traefik milik project `n8n` untuk HTTPS.

**Bukan produksi.** Odoo produksi (7 outlet + POS) nanti di VPS terpisah.

## Sebelum deploy

1. Tambahkan record DNS di akun Hostinger pemilik `obonksteak.id`:
   `A  odoo-staging  187.124.139.69`
2. Isi Environment project dari `.env.example`. File `.env` lokal (diabaikan git) berisi nilai yang dipakai.

## Isi project

API Docker Hostinger menerima file compose **maksimal 8192 karakter**, jadi file dibuat ringkas (blok bersama `x-odoo-job`). Penjelasan ada di sini, bukan di komentar compose.

| Container | Fungsi |
|---|---|
| `koki-odoo-db` | PostgreSQL 16, hanya network internal, RAM maks 512 MB |
| `koki-odoo-siapkan` | Sekali jalan: buat database `koki_staging`, pasang `base`, ganti password admin. Status `exited` itu normal |
| `koki-odoo-modul` | Sekali jalan: perusahaan PT Koki (Indonesia, IDR), modul `stock`, `purchase`, `mrp`, `account`, `l10n_id`, bahasa Indonesia, bagan akun `id`. Dilewati bila tanda `koki.modul` sudah sama |
| `koki-odoo-datauji` | Sekali jalan, aman diulang: 13 perusahaan anak PT Koki (pola Odoo 12, tanpa Obonk Batam) beserta gudang berkode Odoo 12 dan bagan akun `id`; akses semua perusahaan untuk user internal; data uji "UJI F0 Tenderloin" dan "UJI F0 Supplier". User integrasi sengaja tidak boleh membuat master data |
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

## User integrasi (14 Nov 2026)

- User khusus aplikasi (login tidak harus email sungguhan, misalnya `integrasi-koki-resto`), hak akses Inventory: Administrator dan Purchase: User. Tidak boleh membuat produk atau kontak: master data tetap diurus back office di Odoo.
- API key di `.env` aplikasi (`ODOO_API_KEY`), berlaku maksimal 3 bulan. Jadwalkan rotasi sebelum kedaluwarsa.

## Hasil uji F0 (14 Nov 2026)

`php artisan odoo:uji-f0` lewat JSON-2 dengan user integrasi:

| Panggilan | Hasil |
|---|---|
| Terima barang (`stock.picking`) | WH/IN/00001 selesai, stok 0 → 5 kg |
| Scrap (`stock.move` + `action_scrap`) | SP/00001 selesai, stok 5 → 4 kg |
| Hitung stok (`stock.quant` + `action_apply_inventory`) | stok menjadi 3,5 kg |
| RFQ (`purchase.order`) | P00001 (draft) |

## Kasir restoran uji untuk QR order (30 Nov 2026)

Modul `point_of_sale` dan `pos_restaurant` dipasang di container yang berjalan, tanpa mengubah compose (batas 8192 karakter):

```bash
docker exec koki-odoo odoo -d koki_staging -i point_of_sale,pos_restaurant --no-http --stop-after-init
docker exec -i koki-odoo odoo shell -d koki_staging --no-http < pos-uji.py
docker restart koki-odoo
```

Isi `pos-uji.py` (aman diulang):
- kasir **POS OBONK SOLO** (perusahaan POS OBONK SOLO) dalam mode restoran, tampilan harga termasuk pajak, metode bayar Tunai, tanpa printer dapur;
- denah "Lantai 1" dengan meja 1–10; denah bawaan diarsipkan;
- pajak "PB1 10%" (belum termasuk harga) di PT Koki, karena perusahaan anak memakai pajak dan jurnal induk;
- kategori POS Steak, Snack, dan Minuman;
- pilihan tanpa varian: Kematangan, dan Saus (Black Pepper +Rp5.000);
- 8 menu "UJI …" dan satu paket "UJI Paket Chicken + Minum";
- daftar harga "Harga Obonk Solo" (UJI Sirloin Wagyu Rp179.000, UJI Teh Manis Es Rp10.000);
- hak **Point of Sale: User** untuk user integrasi.

Catatan Odoo 20: `pos.payment.method` butuh `type` (`cash`/`bank`/`pay_later`) yang diisi eksplisit saat dibuat lewat kode. Mode restoran membuat denah bawaan bernama kasir dengan satu meja.

## Draf menu Obonk Solo (6 Des 2026)

`menu-solo.py` menulis draf menu sungguhan dari `database/data/menu-obonk-solo-2025.json` (e-menu Solo 2025, Obonk + Senyawa). Aman diulang (external ID `__import__.koki_menu_solo_*`); JSON ditempelkan di depan skrip:

```bash
cd deploy/odoo-staging
{ printf 'MENU_JSON = r"""'; cat ../../database/data/menu-obonk-solo-2025.json; printf '"""\n'; cat menu-solo.py; } \
  | ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http'
```

Hasil di staging 6 Des 2026:
- 19 kategori POS dan 97 menu (56 Obonk, 41 Senyawa) dengan PB1 10% di luar harga, deskripsi untuk halaman tamu, dan harga di daftar harga "Harga Obonk Solo";
- pilihan tanpa varian Kematangan, Saus, Ukuran (Reguler + selisih harga), Rasa, Penyajian, urut seperti e-menu;
- kasir POS OBONK SOLO menampilkan harga **sebelum** pajak (`iface_tax_included = subtotal`), seperti e-menu;
- 10 produk UJI (termasuk paketnya) diarsipkan; tagihan uji 260-1-000001 tetap memuat baris UJI-nya;
- meja tetap Lantai 1, meja 1–10.

Temuan: harga e-menu sama dengan daftar harga kasir Odoo 12 Solo ("Update Pricelist Umum Obonk Solo Maret 2025"), dan PB1 di Odoo 12 di luar harga, jadi harga cetak adalah harga sebelum pajak. Produk yang menghapus produk lain dari kasir gagal bila produk itu bagian dari paket (`_check_combo_inclusions`); karena itu UJI diarsipkan, bukan dikeluarkan dari kasir.

## Gabung isi pilihan ganda (8 Des 2026)

Aplikasi belum bisa menggabungkan atau menghapus isi daftar pilihan, jadi isi ganda digabung dengan `gabung-pilihan.py` (aman diulang). Tanpa `JALANKAN=1` hanya uji kering:

```bash
cd deploy/odoo-staging
ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < gabung-pilihan.py
ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < gabung-pilihan.py
```

Isi yang dipakai paling banyak menu aktif disimpan dan diberi nama akhir, jadi id pilihan di menu dan pesanan tetap. Menu aktif yang memakai isi lain dipindah ke isi itu (harga tambahan ikut). Isi lain diberi akhiran " (ganda)" lalu diarsipkan. Menu arsip tidak diubah, karena melepas isi dari menu membuat Odoo menghapus pilihan itu juga dari baris penjualan lama. Sesudahnya jalankan sinkron menu aplikasi.

Hasil 8 Des 2026, kelompok Saus: isi 28 "Barbeque" (15 menu) menjadi **BBQ**, isi 29 "Blackpepper" (14 menu) menjadi **Black Pepper**; isi 10 "BBQ" dan 12 "Black Pepper" dari `pos-uji.py` (hanya di menu UJI yang diarsipkan) menjadi "… (ganda)" dan diarsipkan. Setelah sinkron, 97 menu Solo di aplikasi cocok dengan daftar dan halaman tamu menampilkan BBQ / Mushroom / Black Pepper.

## Hak user integrasi untuk kelola meja dan menu (8 Des 2026)

User integrasi (`integrasi-koki-resto`) ditambah grup **Point of Sale / Administrator** (menulis `restaurant.table`) dan **Products / Create** (`product.group_product_manager`: `product.template`, pilihan, dan `product.pricelist.item`). Point of Sale / Administrator saja tidak cukup untuk produk dan daftar harga. Grup lain (Inventory / Administrator, Purchase / User, Point of Sale / User) tetap.

Uji 8 Des 2026 dari aplikasi staging: Meja 11 ditambah (2 kursi), diubah jadi 3 kursi, lalu dikeluarkan lagi (`restaurant.table` 12 diarsipkan; denah tetap 10 meja · 40 kursi). Menu "UJI Kelola Steak" (template 957, pilihan disalin dari Sirloin Meltique) dibuat lewat persetujuan, harganya diubah Rp99.000 → Rp105.000, lalu dihapus (diarsipkan); "UJI Kelola Steak 2" (958) menguji urutan pilihan lalu diarsipkan. Setiap perubahan meninggalkan catatan ber-`APP:` di chatter produk.

## Logo Obonk di kasir (2 Des 2026)

Kasir Obonk memakai logo Obonk, bukan logo bawaan Odoo. Logo ini tampil di struk, layar masuk kasir, dan layar pelanggan. `logo-obonk.py` memasang `public/brand/obonk/logo-merah.png` sebagai logo perusahaan **POS OBONK ...** saja. Perusahaan outlet untuk stok dan pembelian, PT Koki, dan Bebek H. Slamet tidak diubah. Skrip aman dijalankan ulang (cara menjalankan ada di kepala skrip), dan kasir memakai logo baru setelah dimuat ulang.

Diterapkan 2 Des 2026 ke POS OBONK SOLO, BALI, BUARAN, dan JATIWARINGIN.

## Uji tagihan meja dari aplikasi (4 Des 2026)

Untuk P5 dibuka sesi kasir **POS OBONK SOLO/00001** (admin, kas awal 0). Di Meja 5 ada tagihan draft **260-1-000001** berisi menu UJI dari aplikasi. Sesi dan tagihan ini sengaja dibiarkan supaya bisa dilihat di layar kasir. Hapus tagihannya dari kasir (atau minta lewat Claude) sebelum menutup sesi.

Uji pembatalan 5 Des 2026 pada tagihan yang sama: satu baris uji dihapus dan satu dikurangi, satu kentang dibatalkan lewat aplikasi dengan PIN manager (catatan di tagihan), dan baris kentang yang tersisa dihapus untuk menguji `odoo:cek-tagihan`. Tagihan 260-1-000001 sekarang berisi 3 baris UJI (Rp415.800) dan masih draft.

Uji menu sungguhan 6 Des 2026 (P6) pada tagihan yang sama: Sirloin Meltique (Reguler, Medium, Barbeque) Rp114.000 dan Teh (Es) Rp6.000 dari aplikasi, dengan PB1. Tagihan 260-1-000001 sekarang berisi 5 baris (3 UJI lama, 2 menu sungguhan), total Rp547.800, masih draft. Bersihkan sebelum uji internal (checklist pilot).

## Kasir Obonk Solo pindah ke perusahaan OBONK SOLO, dan persediaan perpetual (9 Des 2026)

Keputusan: satu perusahaan per outlet, outlet = cabang PT Koki, persediaan perpetual dengan biaya rata-rata (lihat "Alur keuangan dan peralihan Obonk Solo" di `docs/rencana-lapisan-input-odoo.md`).

- `penilaian-perpetual.py` (diterapkan 9 Des 2026 ke OBONK SOLO): penilaian perpetual + AVCO sebagai bawaan kategori cabang, akun PT Koki baru **51000020 Beban Waste Bahan** dan **51000030 Selisih Hitung Stok** (Cost of Revenue), lokasi Scrap dan Inventory adjustment cabang diberi akun itu. Diuji di transaksi yang dibatalkan: waste 0,5 kg buncis → Beban Waste Bahan Rp9.150 / Inventory; hitung kurang 0,25 kg → Selisih Hitung Stok / Inventory; keduanya tercatat atas nama cabang OBONK SOLO walau jurnal STJ milik PT Koki. `SALDO_AWAL=1` untuk hitung stok awal (akun lawan ekuitas).
- `pindah-kasir-solo.py`: kasir "POS OBONK SOLO" dibuat ulang di OBONK SOLO (sesi, jurnal, dan gudang kasir lama terikat ke perusahaan lama) dengan pengaturan kasir lama, jurnal Tunai/QRIS dan metode bayar cabang, daftar harga dipindah, lantai beserta 45 meja dipindah (id meja tetap, kode QR aplikasi tidak berubah), kasir lama diarsipkan, perusahaan lama diberi akhiran "(tidak dipakai)" (tidak diarsipkan, supaya tagihan uji lama tetap terbaca), sesi kasir baru dibuka. Sesudahnya `php artisan odoo:sinkron-outlet` dan `odoo:sinkron-menu` di aplikasi. Diterapkan 9 Des 2026: kasir #5, sesi POS OBONK SOLO/00007, kode QR 45 meja tidak berubah.
- `menu-solo.py`, `pos-uji.py`, `tanpa-pb1.py`, `susun-meja.py`, dan `logo-obonk.py` sudah menunjuk perusahaan atau kasir yang baru.
