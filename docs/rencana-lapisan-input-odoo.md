# Rencana: Lapisan Input untuk Odoo

Versi 0.1 · 11 November 2026 · Pendamping prototipe di `prototype/index.html`

## Tujuan

Staf outlet dan back office memasukkan data lewat layar sederhana. Odoo tetap menjadi sistem resmi untuk stok, pembelian, akuntansi, dan laporan. Aplikasi ini tidak menyimpan "versi kedua" dari data Odoo; ia hanya formulir yang lebih mudah, ditambah antrean persetujuan.

Kelak lapisan yang sama dapat dijual sebagai produk untuk grup restoran lain yang memakai Odoo, bersama QR order dan KDS.

## Lingkup layar

| Pengguna | Layar | Ditulis ke Odoo sebagai | Catatan |
|---|---|---|---|
| Staf outlet (HP/tablet) | Terima barang | Validasi penerimaan PO (`stock.picking`) | Jumlah aktual per item, foto surat jalan wajib, selisih memicu notifikasi ke purchasing, sisa menjadi backorder |
| | Stock opname | Penyesuaian stok (`stock.quant`, kuantitas hitung) | Hitung buta: stok sistem tidak ditampilkan. Diterapkan setelah disetujui back office |
| | Catat waste | Scrap dengan alasan (Odoo 20: `stock.move` + `action_scrap`; model `stock.scrap` sudah dihapus) | Foto wajib di atas ambang (usulan Rp100.000). Di atas ambang persetujuan, ditahan di aplikasi sampai disetujui |
| | Minta barang | RFQ draft (`purchase.order`) | Purchasing menggabungkan dan mengonfirmasi |
| Back office (laptop) | Persetujuan | Konfirmasi PO, terapkan opname, validasi scrap | Satu antrean untuk semua outlet |
| | Tagihan supplier | Vendor bill draft (`account.move`) terhubung ke baris PO | Cocokkan PO, penerimaan, dan faktur; baris yang tidak cocok ditandai |
| | Resep & HPP | Bill of Materials (`mrp.bom`, tipe kit) | HPP dari harga beli terakhir; food cost per outlet |
| | Harga per outlet | Daftar harga POS (`product.pricelist`) dengan tanggal berlaku | Satu tabel untuk semua outlet |

Pemakaian bahan dari penjualan tetap otomatis di Odoo: produk menu memakai BoM tipe kit, sehingga penjualan POS mengurangi bahan. **Verifikasi perilaku ini di versi Odoo yang dipilih saat F0.**

## Keputusan tampilan (11 Nov 2026)

Prototipe: `prototype/obonk-app.html`. Perbandingan alternatif: `prototype/layout-obonk.html`.

- **Staf, HP pribadi:** layout A. Satu kolom tombol besar, tugas paling mendesak di atas.
- **Staf, tablet dapur bersama:** layout C. Pilih nama, PIN 4 digit, terkunci otomatis setelah 2 menit tidak dipakai. Antrean "mengirim / di Odoo" tampil di layar.
- **Back office:** beranda D (satu kartu per outlet: food cost, waste, hitung stok, kiriman) dan halaman persetujuan E (daftar di kiri, detail, foto, dan keputusan di kanan; alasan wajib saat menolak).
- **Brand:** nuansa Obonk Steak & Ribs, dengan PT Koki sebagai induk. Warna merah masih perkiraan dari logo Instagram; perlu kode warna dan file logo resmi.

## Arsitektur

```
HP/tablet staf ─┐                       ┌─> Odoo (versi terbaru)
                ├─> Aplikasi (Laravel) ─┤     stok, pembelian, akuntansi, POS
Laptop BO ──────┘    + antrean job      └─> penyimpanan foto
```

- **Laravel + Inertia + Vue 3, sebagai PWA.** Satu codebase untuk HP, tablet, dan laptop. Stack yang paling produktif untuk tim kecil dengan Claude Code.
- **Adapter Odoo.** Semua panggilan ke Odoo lewat satu lapisan (`OdooClient` + kelas per dokumen: `ReceiptService`, `ScrapService`, dll.). Odoo 19 memperkenalkan JSON-2 API dan RPC lama dijadwalkan dihentikan, jadi jangan tersebar `execute_kw` di seluruh kode. Pilih protokol saat F0.
- **Tulis lewat antrean, bukan langsung.** Input staf disimpan dulu di database aplikasi, lalu job menulis ke Odoo dengan retry. Setiap input punya ID unik yang juga disimpan di Odoo (field `x_app_ref`), sehingga retry tidak membuat dokumen ganda.
- **Tahan sinyal lemah.** Gudang dan cold storage sering tanpa sinyal. PWA menyimpan input di perangkat (IndexedDB) dan mengirim saat online. Staf melihat status per input: menunggu, terkirim, atau gagal.
- **Data acuan di-cache.** Produk, satuan, PO terbuka, dan supplier disalin berkala dari Odoo agar layar cepat dan tetap bisa dibuka saat offline.
- **Foto** disimpan di object storage dan dilampirkan ke dokumen Odoo (`ir.attachment`).
- **Modul Odoo kecil (`resto_bridge`)**, hanya untuk field tambahan seperti `x_app_ref` dan alasan scrap bila versi standar belum cukup. Tidak ada kustomisasi alur Odoo.

## Akses dan audit

- Staf masuk dengan PIN per orang di perangkat outlet yang terdaftar. Back office memakai login penuh dengan peran (purchasing, finance, manajer).
- Back office mengelola staf dan PIN di aplikasi (menu Staf, 6 Des 2026): PIN acak 4 digit, ditampilkan sekali, disimpan sebagai hash. PIN baru, nonaktif, atau pindah outlet langsung mengeluarkan staf itu dari semua perangkat. Menu Perangkat dan Staf hanya untuk peran back office dan admin.
- Aplikasi menulis ke Odoo dengan user teknis. Nama staf, waktu, dan perangkat dicatat di aplikasi dan di catatan dokumen Odoo.
- **Cek lisensi:** jika memakai Odoo Enterprise, konfirmasi ke Odoo/partner bahwa pola user teknis ini sesuai ketentuan langganan. Jangan berasumsi ini menghemat lisensi.
- Siapkan `tenant_id` di tabel aplikasi sejak awal, karena lapisan ini kelak bisa menjadi produk multi-tenant.

## Tahapan

| Tahap | Isi | Selesai bila |
|---|---|---|
| **F0** Fondasi | Upgrade Odoo ke versi terbaru dengan modul standar. Rapikan master data: produk, satuan, supplier, BoM. Pilih protokol API. Uji panggilan inti (validasi penerimaan, scrap, opname) dari skrip | Empat panggilan inti berhasil di Odoo staging |
| **F1** Staf: terima barang + waste | Satu outlet pilot, mode offline, foto, audit | Seminggu tanpa input hilang atau ganda; staf tidak perlu dibantu |
| **F2** Opname + minta barang + persetujuan | Hitung buta, antrean persetujuan BO | Satu siklus opname mingguan selesai lewat aplikasi |
| **F3** Back office: tagihan, resep & HPP, harga | Pencocokan 3 arah, editor BoM, tabel harga. Buku resep dan HPP per resep sudah ada (L3 tahap A, 17 Des 2026); menulis BoM kit ke Odoo belum | Finance memakai aplikasi untuk satu bulan tagihan |
| **F4** Tujuh outlet | Roll out, pelatihan, monitoring | Semua outlet aktif; Odoo hanya dibuka back office untuk laporan |
| **F5** Laporan keuangan | Odoo satu-satunya buku besar; neraca saldo dan PB1 per outlet, laba rugi manajemen per outlet di aplikasi (baca-saja dari jurnal Odoo), food cost, laporan resmi di Odoo. Rincian L0–L4: "Laporan keuangan dan tahapan sesudah 1 Januari" | Finance menutup buku bulanan dari Odoo dan aplikasi tanpa buku kedua |

Setelah F4, lanjut ke QR order + KDS di atas fondasi yang sama. **Diubah 30 Nov 2026:** QR order + KDS dimajukan dan dibangun paralel dengan pilot inventaris (lihat "POS restoran dan QR order").

## Keputusan yang dibutuhkan

1. Versi Odoo target, edisi (Community/Enterprise), dan hosting (Odoo Online, Odoo.sh, atau server sendiri). Odoo Online membatasi modul kustom, sehingga `resto_bridge` mungkin perlu diganti field Studio.
2. Outlet pilot untuk F1.
3. Ambang foto dan persetujuan waste (usulan: foto di atas Rp100.000, persetujuan di atas Rp250.000). Usulan ini dipakai sebagai bawaan dan bisa diubah per server lewat `WASTE_PHOTO_THRESHOLD` dan `WASTE_APPROVAL_THRESHOLD`.
4. Siapa yang menyetujui permintaan beli dan selisih opname per outlet.
5. Termin pembayaran per supplier sudah tercatat di Odoo atau belum.

## Temuan F0 di Odoo 20 (14 Nov 2026)

- Staging: Odoo 20 Community di `https://odoo-staging.obonksteak.id` (lihat `deploy/odoo-staging`).
- Protokol API dipilih: **JSON-2** (`/json/2/<model>/<method>`, parameter bernama, API key bearer). RPC lama (`/jsonrpc`) dijadwalkan dihapus di Odoo 22; layanan `db` sudah hilang di Odoo 20.
- Setiap panggilan JSON-2 adalah transaksi sendiri. Writer harus tahan terhadap kegagalan di antara dua panggilan (contoh: WasteWriter menyelesaikan scrap draft yang tertinggal).
- API key berlaku paling lama 3 bulan. Rotasi key user integrasi masuk jadwal operasional.
- `stock.scrap` dihapus: scrap = `stock.move` ke lokasi scrap lalu `action_scrap`. Bila stok kurang, Odoo membalas dengan aksi jendela, bukan error.
- `stock.move` memakai `uom_id` (bukan `product_uom`) dan tidak punya field `name`; nomor dokumennya di `reference`.
- Produk distok: `type = consu` dan `is_storable = True` (di layar tampil sebagai "Tracking").
- Uji F0: `php artisan odoo:uji-f0` menjalankan terima barang, scrap, opname, dan RFQ dengan data berlabel "UJI F0". **Lulus 14 Nov 2026** di staging dengan user integrasi (WH/IN/00001, SP/00001, opname 3,5 kg, P00001).
- Terima barang (dibangun 14 Nov 2026): `button_validate` dengan konteks `skip_backorder` memvalidasi tanpa wizard dan membuat backorder untuk sisa (sama dengan tombol "Create Backorder"). Baris yang tidak di-`picked` ikut ke backorder. `ir.attachment` di Odoo 20 tidak punya `datas` lagi: isi file lewat `raw` (base64 di JSON). Uji di staging: P00002 6 kg diterima 4,5 kg → OSOLO/IN/00002 selesai dengan foto dan catatan, sisa 1,5 kg menjadi OSOLO/IN/00003.
- Hitung stok (dibangun 15 Nov 2026): `stock.quant.create` dengan konteks `inventory_mode` mengisi `inventory_quantity` (memakai quant yang ada), lalu `action_apply_inventory` dengan konteks `inventory_name` membuat gerakan ke lokasi "Inventory adjustment" ber-referensi nama itu. Bila stok berubah di antara keduanya, Odoo membalas wizard `stock.inventory.conflict`. Aplikasi menerapkan selisih saat hitung di atas stok saat disetujui. Uji di staging: stok 9 kg, dihitung 8,5 kg, waste 0,2 kg sesudah hitung, disetujui → stok 8,3 kg.
- Minta barang (dibangun 15 Nov 2026): supplier di Odoo 20 dikenali dari `supplier_rank > 0` (tidak ada lagi boolean `supplier` seperti Odoo 12), jadi impor kontak dari Odoo 12 harus mengisi `supplier_rank` ≥ 1 untuk supplier. Field `note` di RFQ adalah "Terms and Conditions" yang tercetak untuk supplier; catatan staf ditulis sebagai catatan internal (`message_post` dengan `mail.mt_note`). `date_planned` harus diisi per baris; nilai di tingkat order tidak diteruskan ke baris saat create. Mengisinya per baris tidak menghalangi Odoo menghitung harga. Deskripsi baris (`name`) memang kosong di Odoo 20: nama produk tampil terpisah. Uji di staging: UJI F0 Tenderloin 3,5 kg untuk 17 Nov dari tablet Obonk Solo, disetujui dengan UJI F0 Supplier → RFQ draft P00003 di OBONK SOLO (operasi OBONK SOLO: Receipts), kedatangan 17/11 09.00 WIB, dengan catatan internal.
- Sinkron produk (dibangun 20 Nov 2026): `standard_price` di Odoo 20 bergantung perusahaan (*company dependent*). Di staging, UJI F0 Tenderloin berbiaya 185.000 di PT Koki tetapi 0 di semua perusahaan outlet, karena belum pernah dibeli di sana. Aplikasi menyimpan biaya per perusahaan outlet dan memakai biaya PT Koki (induk) sebagai cadangan, sehingga nilai waste tidak menjadi 0. **Untuk impor data induk:** isi biaya produk setidaknya di PT Koki, atau per perusahaan outlet bila harga beli outlet berbeda. Produk yang diambil hanya yang `is_storable`; produk menu (kit) tidak ikut. Kategori bawaan Odoo 20 hanya "Goods/Expenses/Services", jadi kategori seperti "Daging" perlu dibuat saat impor agar tab kategori di layar staf berguna.
- Foto waste (dibangun 22 Nov 2026): `stock.move` di Odoo 20 punya `scrap_reason_tag_ids` (model `stock.scrap.reason.tag`, di staging awalnya kosong) tetapi **tidak punya chatter**. Alasan dari staf menjadi tag alasan scrap (dicari lewat nama; dibuat sekali oleh user integrasi bila back office belum membuatnya), sehingga laporan scrap Odoo bisa dikelompokkan per alasan. Foto dilampirkan ke gerakan scrap (`ir.attachment`, `res_model = stock.move`) dengan deskripsi siapa, kapan, dan catatan staf, sebelum `action_scrap`, agar bukti tetap ada walau stok kurang. Gerakan yang baru dibuat langsung berstatus `assigned` (stok dicadangkan) sampai di-scrap. Uji di staging: tag "Basi / busuk" dibuat, gerakan draft UJI dengan tag dan lampiran foto terbaca benar, lalu dihapus; stok dan cadangan tidak berubah. Belum dicek: apakah layar scrap Odoo 20 menampilkan lampiran gerakan; bila tidak, foto tetap bisa dibuka lewat aplikasi dan menu Technical > Attachments.
- User integrasi tidak diberi hak membuat produk/kontak (Odoo 20 punya grup "Products / Create"). Master data dibuat di Odoo oleh back office.
- Sisa F0 di luar kode: rapikan master data sungguhan (produk, satuan, supplier, BoM) dan buat gudang serta lokasi scrap per outlet.

## Deploy aplikasi staging (21 Nov 2026)

Aplikasi disiapkan sebagai project Docker `koki-app` di VPS yang sama dengan Odoo staging (`deploy/app-staging`): web, worker antrean, penjadwal, dan PostgreSQL sendiri, di belakang Traefik project n8n. Kode dikirim per commit lewat SSH dan di-build di VPS, tanpa registry atau GitHub. Sebelum dibuka ke internet: pendaftaran akun lewat web ditutup (user baru dulu otomatis berperan `back_office`), akun dan staf dibuat lewat perintah dengan password dan PIN acak, dan header proxy hanya dipercaya dari jaringan privat. Seluruh tes lulus di PostgreSQL 16. Menunggu: record DNS `resto-staging`, akses SSH ke VPS, dan `.env` server.

## Mode offline, fase 1 (23 Nov 2026)

Catat waste dan Terima barang kini tersimpan di HP/tablet bila sinyal hilang saat menyimpan, lalu terkirim otomatis begitu ada sinyal, tanpa dobel (`client_ref`). Keputusan:

- **Lingkup.** Hanya waste dan terima barang. Hitung stok dan Minta barang tetap memakai draf di perangkat dan butuh sinyal saat dikirim, karena hitung stok dibandingkan dengan stok Odoo saat dikirim.
- **Belum ada cache halaman.** Form harus sudah terbuka sebelum masuk area tanpa sinyal. Cache halaman (service worker) menjadi fase 2 bila pilot menunjukkan perlu; di tablet bersama, halaman yang di-cache bisa memuat sesi staf sebelumnya.
- **Kartu staf.** Setiap input yang tertahan membawa "kartu staf" dari saat PIN dimasukkan (bertanda tangan, terikat ke satu perangkat, berlaku 72 jam). Input tercatat atas nama pencatatnya walau terkirim setelah tablet dipakai orang lain. Kartu gugur bila perangkat dicabut, staf nonaktif atau pindah outlet, atau PIN diganti.
- **Waktu dicatat.** Disimpan terpisah dari waktu masuk server (`recorded_at`), dihitung dari umur input menurut jam perangkat, sehingga jam HP yang salah tidak berpengaruh. Persetujuan menampilkan keduanya bila berbeda.
- **Urutan hitung stok** memakai waktu dicatat. Input terlambat yang dicatat sebelum hitung stok yang masih ditahan menjadi penghalang dan ikut dihitung ulang. Yang dicatat sebelum hitung stok yang **sudah disetujui** ditahan untuk back office dengan peringatan, karena stok fisiknya sudah terhitung. Untuk waste, biasanya ditolak. Untuk terima barang, disetujui (PO tetap diterima di Odoo) lalu barangnya dihitung ulang. Penerimaan yang ditolak kembali ke daftar kiriman.
- **Tablet bersama** yang menyimpan tanpa sinyal langsung menutup layar sampai staf keluar, supaya orang berikutnya masuk dengan PIN sendiri.

## Beranda back office, layout D (29 Nov 2026)

Halaman `/dashboard` ("Hari ini") menggantikan halaman bawaan template dan menjadi halaman pertama back office. Isinya satu kartu per outlet: waste hari ini dan minggu ini, status hitung stok minggu ini (dengan selisih terbesar dari hitung yang sudah disetujui), kiriman hari ini dan yang terlambat, serta input yang gagal ke Odoo. Di bawahnya ada daftar "Perlu perhatian".

Keputusan:

- **Input yang gagal ke Odoo** kini terlihat dan bisa **dikirim ulang** dari beranda. Sebelumnya hanya staf yang melihat "Gagal, back office dicek". Kirim ulang aman karena setiap writer mencari dokumen `APP:<uuid>` yang sudah ada.
- **Selisih penerimaan** (kurang atau lebih dari pesanan) tampil di daftar selama 7 hari sebagai pemberitahuan untuk purchasing. Kekurangan yang sudah terkirim menjadi kiriman susulan di Odoo, yang perlu dibatalkan bila supplier tidak mengirim sisanya. Pemberitahuan ke luar aplikasi (aktivitas Odoo atau email) belum dibuat.
- **Food cost** belum dihitung, karena butuh BoM dan penjualan POS di Odoo 20 (F3).
- Hari dan minggu dihitung dengan WIB, menurut waktu dicatat staf. Input yang tertahan di HP terhitung pada hari dicatat.

## Impor data induk ke Odoo 20 staging (30 Nov 2026)

Tujuannya supaya pilot Obonk Solo bisa memakai bahan sungguhan.

**Keputusan:**
- **Impor percobaan memakai rekomendasi otomatis**, karena keputusan back office di Excel masih kosong. Back office meninjau hasilnya di Odoo staging dan di aplikasi. Untuk produksi, impor diulang dengan keputusan final.
- **Data ditulis oleh perintah aplikasi dengan API key admin sementara.** User integrasi tetap tanpa hak membuat produk, dan key admin dicabut setelah impor.

**Isi tahap ini:**
- satuan `pcs`, `porsi`, dan `ekor` (Odoo 20 sudah punya kg, g, L, ml);
- kategori di bawah induk "Bahan";
- 740 bahan distok, dipakai bersama semua perusahaan;
- biaya per perusahaan outlet;
- 538 supplier: yang tercatat di beberapa outlet digabung dan dipakai bersama, yang hanya ada di satu outlet tetap milik perusahaan outlet itu;
- 286 harga supplier untuk bahan dan supplier tersebut.

**Belum diimpor:** menu kasir, resep, perlengkapan, dan biaya/jasa (F3). Stok awal juga tidak diimpor: stok Odoo 12 sudah basi, jadi stok awal diambil dari hitung stok pertama lewat aplikasi.

**Konversi satuan.** Hampir semua bahan Odoo 12 bersatuan PCS dengan ukuran di nama produk. Biaya, harga supplier, dan jumlah minimum beli dikonversi ke satuan baru lewat "isi per PCS". Contoh: Rp85.000 per pack 2,5 kg menjadi Rp34.000 per kg.

**Hasil di staging (30 Nov):**
- Impor selesai dalam ±50 detik, dan pengecekan ulang cocok dengan rencana.
- Menjalankan ulang tidak menambah satu record pun.
- Setelah sinkron, aplikasi staging menampilkan 741 bahan untuk Obonk Solo, termasuk 1 produk uji lama. 274 di antaranya punya biaya khusus Solo; sisanya memakai biaya rata-rata outlet. Ada 266 supplier untuk Solo.
- Key admin sudah dihapus dari `.env` lokal dan perlu dicabut di Odoo.

**Temuan:**
- Excel rekomendasi lama menandai 10 supplier bersama Odoo 12 (yang tidak terikat ke perusahaan) sebagai "hanya Batam". Aturannya sudah diperbaiki, dan `rencana_impor.py` tetap mengimpor supplier tersebut walau dari Excel lama. Bila back office sudah mulai mengisi Excel lama, baris supplier itu perlu dicek ulang.
- Odoo 20 tidak punya lagi satuan beli terpisah (`uom_po_id`); kemasan beli menjadi `uom_ids` ("Packagings"). Harga supplier dicatat per satuan produk.
- User integrasi tidak boleh membaca external ID (`ir.model.data`), jadi uji kering tanpa key admin tidak bisa melihat data yang sudah diimpor sebelumnya.

## POS restoran dan QR order (30 Nov 2026)

**Alur yang diminta:**

```
Pelanggan scan QR di meja dan memesan
  → service station mengonfirmasi ke pelanggan
  → layar dapur dan bar
  → menu yang sudah keluar dari dapur masuk ke tagihan kasir
```

**Keputusan:** tagihan, pembayaran, pajak, dan stok tetap di kasir **Odoo POS Restaurant** (Community). Aplikasi mengisi bagian yang tidak ada di Odoo Community:
- QR order dengan langkah konfirmasi service station. QR self-order bawaan Odoo langsung masuk ke kasir, tanpa konfirmasi.
- Layar dapur/bar. Preparation display hanya ada di Enterprise.

**Temuan dari kode Odoo 20 di staging:**
- `pos.order.sync_from_ui` adalah method publik, dan QR self-order Odoo juga memakainya.
  - Pesanan draft ber-`table_id` digabung ke tagihan terbuka meja itu (`pos_restaurant._get_open_order`).
  - Baris ber-`uuid` yang sudah ada menjadi update, sehingga aman diulang.
  - Setelah itu Odoo memanggil `notify_synchronisation`, sehingga layar kasir ikut diperbarui.
- Syaratnya: ada sesi kasir yang terbuka, dan Odoo tidak punya printer dapur (preparation printer), supaya kasir tidak diminta mengirim ke dapur lagi.
- Kolom wajib di `pos.order` (`amount_*`) dan `pos.order.line` (`price_subtotal*`) harus diisi oleh pengirim. Perhitungan harga diuji di tahap tagihan (P5).
- Perusahaan anak di staging memakai jurnal dan pajak perusahaan induk (PT Koki). Metode bayar butuh `type` yang diisi eksplisit.

**Data menu Odoo 12 belum siap dibawa:**
- 533 menu aktif di POS, semuanya di perusahaan PT KOKI, dengan harga produk Rp1. Harga sebenarnya ada di daftar harga per outlet, yang belum diekspor.
- Saus dan cara masak tertanam di nama, misalnya 232 menu steak bakar seperti "SIRLOIN WAGYU ALA BALI".
- Menu Odoo 20 dirancang ulang oleh back office menjadi produk + pilihan tanpa varian (kematangan, saus) + daftar harga per kasir. Pengembangan aplikasi memakai menu UJI di staging.

**Tahapan, satu branch per tahap:**

| Tahap | Isi | Status |
|---|---|---|
| P1 Menu & meja | POS Restaurant + menu UJI di staging, `odoo:sinkron-menu`, back office Menu dan Meja & QR, halaman menu dari QR (baca saja) | Dibangun 30 Nov 2026 |
| P2 Pesan dari meja | Keranjang, pilihan, catatan, `client_ref`, harga dihitung server, rate limit, status pesanan. Tampilan mengikuti e-menu Obonk | Dibangun 1 Des 2026 |
| P3 Service station | Pesanan baru berbunyi; konfirmasi, ubah, atau tolak; menu habis | Dibangun 2 Des 2026 |
| P4 Layar dapur & bar | Per stasiun (kategori POS → dapur/bar), timer, tombol siap/keluar. Polling 3–5 detik dulu | Dibangun 3 Des 2026 |
| P5 Tagihan ke kasir | Writer + job: baris yang keluar dari dapur → `sync_from_ui` ke meja | Dibangun 4 Des 2026 |
| P6 Pilot Obonk Solo | Menu sungguhan, perangkat (tablet service station, layar dapur dan bar, Wi-Fi, stiker QR), pelatihan | |

**Keputusan bersama finance sebelum P6:** kasir outlet pilot pindah dari Odoo 12 ke Odoo 20. Ini sama dengan mulai memakai Odoo 20 untuk akuntansi outlet itu. Diputuskan 9 Des 2026: Obonk Solo mulai 1 Januari 2027, kasir di perusahaan OBONK SOLO (lihat "Alur keuangan dan peralihan Obonk Solo").

**Hasil P1 di staging:**
- Modul `point_of_sale` dan `pos_restaurant` terpasang.
- Kasir "POS OBONK SOLO" dibuat dalam mode restoran: 10 meja, PB1 10%, daftar harga Solo, dan 8 menu UJI dengan pilihan. Satu paket dibuat untuk menguji bahwa paket dilewati.
- Sinkron membaca semuanya dengan user integrasi (hak Point of Sale: User).
- Harga Sirloin mengikuti daftar harga Solo: Rp179.000, tampil Rp196.900 dengan PB1.

**P2 (1 Des 2026):**
- Halaman pelanggan memakai tampilan e-menu Obonk Solo 2025: sampul "Steak bakar beneran" dengan emblem api, kategori bergantian merah bata dan krem, nama menu huruf besar, deskripsi di bawahnya, harga dalam ribuan.
- Deskripsi menu diambil dari Odoo (`public_description`, atau deskripsi penjualan). Back office mengisinya di produk Odoo saat merancang menu.
- Pesanan dari QR hanya diterima bila back office membukanya per outlet (Meja & QR). Default ditutup sampai layar service station (P3) ada.
- Pelanggan tidak perlu Wi-Fi outlet; data seluler cukup. Supaya orang yang memotret QR tidak bisa memesan dari rumah, back office mengisi lokasi outlet dan radius (default 150 m) di Meja & QR. HP meminta izin lokasi saat pesanan dikirim; di luar radius atau tanpa izin, pesanan ditolak dengan saran memanggil pelayan. Server hanya menyimpan jarak, bukan koordinat pelanggan. Lokasi HP bisa dipalsukan, jadi konfirmasi pelayan di meja (P3) tetap pengaman utama.
- E-menu Solo juga berisi menu Senyawa (kudapan & seduhan) dengan desain sendiri. Untuk sekarang semua kategori memakai tampilan Obonk.

**P3 (2 Des 2026):**
- Service station adalah jenis perangkat baru di menu Perangkat. Pelayan masuk dengan PIN sekali per shift; layar tidak terkunci setelah tiap aksi. HP dan tablet staf lain juga bisa membuka "Pesanan meja" dari beranda.
- Pesanan baru berbunyi (setelah pelayan menekan "Nyalakan suara", aturan browser). Pesanan yang menunggu lebih dari 5 menit diberi bingkai kuning, lebih dari 10 menit merah.
- Pelayan mengonfirmasi setelah mengecek ke meja. Porsi boleh dikurangi atau dihapus, tidak ditambah; tambahan dipesan lagi lewat QR atau kasir. Penolakan wajib beralasan dan alasannya tampil di HP tamu.
- Menu habis berlaku sampai akhir hari dan kembali tersedia sendiri besoknya.

**P4 (3 Des 2026):**
- Layar dapur dan layar bar adalah jenis perangkat baru di menu Perangkat. Staf masuk dengan PIN sekali per shift, dan header memakai logo Obonk. Dari beranda staf, HP atau tablet lain juga bisa membuka layar dapur atau bar sebagai cadangan.
- Hanya pesanan yang sudah dikonfirmasi pelayan yang tampil. Tiap menu masuk ke dapur atau bar sesuai pilihan stasiun kategorinya di halaman Menu.
- Timer berjalan sejak pesanan dikonfirmasi. Catatan tamu disorot.
- Staf mengetuk menu yang keluar duluan, atau "Semua keluar" untuk satu meja. Salah ketuk bisa dikembalikan dalam 30 menit. Jam keluar ini yang nanti dipakai untuk mengisi tagihan meja di kasir Odoo (P5).

**P5 (4 Des 2026):**
- Menu yang ditandai keluar di dapur/bar masuk ke tagihan meja di kasir Odoo POS sekitar 2 menit kemudian. Jeda ini supaya salah ketuk masih bisa dikembalikan; setelah masuk tagihan, menu dihapus di kasir.
- Satu meja tetap satu tagihan. Pesanan dari aplikasi bergabung dengan tagihan yang sudah dibuka kasir untuk meja itu, dan kasir bisa menambah menu sendiri. Pembayaran dan pajak tetap di kasir.
- Kasir harus sudah membuka sesi. Bila belum, pengiriman dicoba ulang, lalu tampil di "Perlu perhatian" back office sebagai "Tagihan Meja N · …" dengan tombol Kirim ulang.
- Tiap menu dikirim sekali: baris yang sudah ada di Odoo (termasuk di tagihan yang sudah dibayar) tidak dikirim lagi.
- Diuji di staging 4 Des 2026 dengan sesi kasir POS OBONK SOLO/00001. Tagihan Meja 5 (260-1-000001) menerima menu dari aplikasi dengan pilihan dan catatan, dan totalnya sama dengan jumlah semua baris.
- Temuan Odoo 20: saat bergabung ke tagihan meja yang terbuka, Odoo menulis total yang dikirim, bukan menghitung ulang. Penghitung harga bawaan QR order Odoo (`recompute_prices`) juga menghargai ulang baris kasir dan menghapus diskonnya, jadi aplikasi menghitung total gabungan sendiri.

**Pembatalan (5 Des 2026):**

| Tahap | Siapa | Cara |
|---|---|---|
| Belum dikonfirmasi pelayan | Tamu | Tombol "Batalkan pesanan" di HP (seluruh pesanan) |
| Belum dikonfirmasi pelayan | Pelayan | Tolak dengan alasan |
| Di dapur/bar, belum keluar | Koki/bartender (atau lead) | "Batalkan" per menu di layar dapur/bar, bisa sebagian porsi, dengan alasan dan opsi tandai habis |
| Sudah di tagihan kasir | Pelayan/kasir + PIN manager (staf peran lead) | Di service station. Aplikasi menghapus atau mengurangi baris tagihan Odoo dan menulis catatan di tagihan |

- Menu yang tidak kunjung keluar tidak pernah ditagih. Koki membatalkannya dengan alasan; yang dibiarkan muncul di laporan sebagai "Belum keluar".
- Penghapusan langsung di kasir Odoo tetap bisa terjadi, karena peran kasir Odoo tidak bisa dibatasi tanpa modul tambahan. Aplikasi mengecek tagihan tiap 15 menit dan mencatatnya sebagai "tanpa persetujuan".
- Semua pembatalan ada di menu **Pembatalan** back office (per outlet/hari, nilai, alasan, siapa, persetujuan; bisa diunduh CSV untuk finance). Penjualan Odoo sudah tidak memuat menu yang batal.
- Diuji di staging 5 Des 2026: pembatalan dengan PIN manager mengurangi baris di tagihan 260-1-000001, dan Odoo mencatatnya beserta catatan aplikasi. Penghapusan yang ditirukan langsung di Odoo terdeteksi `odoo:cek-tagihan`.

**Persiapan P6, uji internal di staging (6 Des 2026):**

Keputusan: pilot pertama adalah uji internal satu shift di Obonk Solo dengan perangkat sungguhan dan staf sebagai tamu. Tagihan masuk ke kasir Odoo 20 staging; penjualan resmi tetap di Odoo 12, jadi belum butuh keputusan finance. Menu sungguhan dibuat sebagai draf dari e-menu Solo 2025 dan dibandingkan dengan daftar harga Solo di Odoo 12.

- Menu Staf di back office dipasang (lihat "Akses dan audit"), supaya staf pilot dan PIN-nya dibuat tanpa perintah di server.
- Layar service station, dapur/bar, dan status pesanan tamu kini memberi tahu bila tidak tersambung: banner merah "Tidak tersambung sejak …" setelah 15 detik tanpa pembaruan atau saat perangkat offline, dengan bunyi peringatan tiap 30 detik. Sebelumnya layar tampak normal padahal pesanan baru tidak masuk.
- Laporan **Layanan meja** di back office: per outlet dan hari, berapa pesanan masuk dan bagaimana akhirnya, berapa menit sampai pelayan memutuskan dan sampai menu keluar dari dapur dan bar (median, 9 dari 10, terlama), tagihan yang terkirim atau gagal, pembatalan, pesanan per jam, dan daftar pesanan. Dipakai untuk menilai uji internal dan memutuskan lanjut ke tamu sungguhan.
- Panduan dan checklist pilot ada di dokumen [Pilot QR order Obonk Solo](https://claude.ai/artifact/XbVU1uHBSrJSaGPXMVdspM): checklist persiapan, 10 skenario uji internal dengan kolom hasil, panduan per peran (pelayan, dapur dan bar, kasir, kepala outlet dan back office), penanganan masalah, dan kriteria lanjut ke tamu sungguhan.
- **Draf menu sungguhan Obonk Solo** di Odoo 20 staging, dari e-menu Solo 2025: 97 menu (56 Obonk, 41 Senyawa) sebagai produk + pilihan (Kematangan, Saus, Ukuran, Rasa, Penyajian) + daftar harga kasir Solo. Menu UJI diarsipkan.
  - Harga 56 menu Obonk (66 baris termasuk ukuran dan rasa) **sama persis** dengan daftar harga kasir Odoo 12 Solo, dan PB1 di Odoo 12 di luar harga. Jadi harga e-menu adalah harga sebelum pajak; kasir Odoo 20 staging dan halaman tamu menampilkan harga sebelum pajak seperti e-menu, total di akhir termasuk PB1.
  - "Pilihan cara memasak" di e-menu ditentukan saus: Barbeque (ala Obonk, lyonnaise potato), Mushroom dan Blackpepper (pan seared). Di Odoo 12 saus dulu tertanam di nama produk (SIRLOIN WAGYU BBQ, harga Rp1), sekarang dijual sebagai menu polos.
  - Perlu keputusan back office sebelum dipakai sungguhan (Excel banding, sheet "Keputusan back office"): Kematangan untuk steak sapi (tidak ada di e-menu maupun Odoo 12), saus Salmon, gaya Rib Lokal, menu Senyawa yang tidak ada di kasir Odoo 12 Solo, harga tampil sebelum pajak, 11 tambahan yang hanya di kasir (es batu, dus, ice cream, dsb.), dan jumlah meja (data meja Odoo 12 tidak terbaca).

**Kelola meja dan menu oleh kepala outlet (8 Des 2026):**

Keputusan: kepala outlet (staf peran Kepala outlet, dengan PIN) mengelola meja, kursi, dan menu dari HP atau tablet staf; aplikasi menulis perubahannya ke Odoo supaya kasir ikut berubah. Menu baru, ubah harga, dan hapus menu menunggu persetujuan back office; menu kosong, nama/deskripsi/kategori, serta meja dan kursi langsung berlaku. Obonk Solo punya 40 kursi; denah staging 10 meja × 4 kursi, dan kepala outlet menyesuaikannya sendiri.

- **Kelola meja**: tambah meja, ubah nomor dan jumlah kursi, keluarkan meja dari denah, cetak kartu QR. Perubahan langsung dikirim ke denah kasir Odoo; meja yang masih punya pesanan belum ditagih tidak bisa dikeluarkan. Meja baru mendapat kartu QR setelah tersalin (beberapa detik setelah terkirim).
- **Kelola menu**: kosongkan menu sampai dibuka lagi (tamu melihat "Habis", kasir Odoo tetap menampilkannya); ubah nama, deskripsi, atau kategori langsung dikirim ke kasir; harga baru, menu baru (pilihan bisa disalin dari menu lain, misalnya kematangan dan saus), dan hapus menu masuk ke menu Persetujuan back office dulu. Perubahan tercatat di catatan produk Odoo beserta siapa yang meminta dan menyetujui. Menghapus = mengarsipkan produk di Odoo; produk menu dipakai bersama, jadi berlaku juga untuk kasir lain yang menjualnya (sekarang hanya Solo).
- User integrasi Odoo staging diberi grup **Point of Sale / Administrator** (meja) dan **Products / Create** (produk, daftar harga, pilihan menu). Untuk produksi ini berarti key API integrasi bisa membuat dan mengubah produk; key itu tetap hanya di server aplikasi.
- **Back office juga bisa mengubah** (keputusan 8 Des 2026): akun back office dan admin mengubah menu, harga, dan meja dari halaman Menu dan Meja & QR untuk outlet mana pun, dengan aturan yang sama. Karena back office yang menyetujui perubahan kepala outlet, perubahan dari back office (termasuk harga baru, menu baru, dan hapus menu) langsung dikirim ke kasir tanpa persetujuan. Catatan produk di Odoo menulis "oleh <nama> (back office)".

**Pilihan menu dari aplikasi (8 Des 2026):**

- Keputusan:
  - catatan = **catatan cepat + catatan bebas**: catatan cepat adalah kelompok pilihan "boleh beberapa" tanpa harga (mis. Saus dipisah, Tanpa sayur), ikut ke layar dapur dan tagihan kasir seperti pilihan lain; kolom catatan bebas tamu tetap ada;
  - **daftar pilihan bersama** (kelompok dan isinya) hanya diatur back office, di halaman baru **Pilihan menu**;
  - kepala outlet dan back office memasang/melepas kelompok di menu, mencentang isinya, dan mengisi harga tambahan. Untuk kepala outlet, harga tambahan baru atau berubah menunggu persetujuan seperti harga menu; sisanya langsung. Back office selalu langsung.
- Daftar pilihan = atribut Odoo "tanpa varian" beserta nilainya. Atribut Odoo tidak berperusahaan, jadi satu daftar dipakai semua outlet dan brand: mengganti nama atau urutan berlaku di semua menu.
- Pilihan per menu = baris atribut produk di Odoo. Melepas pilihan membuat Odoo menghapus pilihan itu, juga dari baris penjualan lama (uji 8 Des 2026). Nama baris dan harganya tetap, jadi struk dan total tidak berubah; hanya tanda pilihan di baris itu yang hilang, termasuk di tagihan meja yang masih terbuka.
- Temuan: daftar Saus di staging punya nilai ganda (BBQ/Barbeque, Black Pepper/Blackpepper): BBQ/Black Pepper dari `pos-uji.py`, Barbeque/Blackpepper dari draf e-menu. Dirapikan 8 Des 2026 dengan `deploy/odoo-staging/gabung-pilihan.py`: nama yang dipakai **BBQ** (nama di kasir Odoo 12) dan **Black Pepper**. Isi milik menu sungguhan diganti nama (id pilihan tetap), isi ganda milik menu UJI diarsipkan, dan draf menu JSON ikut diubah. Aplikasi belum bisa menggabungkan atau menghapus isi daftar.

## Temuan pilot Obonk Solo (21 Nov 2026)

Uji coba pertama di staging dengan satu HP dan staf uji: terima barang, waste, hitung stok, dan minta barang masuk ke Odoo tanpa error. Satu bug ditemukan dan diperbaiki: waste 1,4 kg dicatat dan **ditahan** sebelum hitung stok, lalu keduanya disetujui. Hitung stok membandingkan dengan stok Odoo yang belum dipotong waste itu, sehingga waste terpotong dua kali (stok −0,4 kg, seharusnya 1 kg). Hal yang sama berlaku untuk terima barang yang tertunda dan hitung stok yang berurutan. Sekarang hitung stok hanya bisa disetujui setelah input yang dicatat sebelum jam hitung diputuskan, dan selisihnya dihitung ulang terhadap stok Odoo yang memuat input-input itu. Bila waste ditolak, kekurangannya tetap muncul sebagai selisih hitung.

## Uji alur stok dengan bahan sungguhan (9 Des 2026)

Sebelumnya alur stok hanya pernah dijalankan dengan UJI F0 Tenderloin. Uji ini memakai 6 bahan hasil impor untuk Obonk Solo di Odoo 20 staging, lewat kode yang dipanggil layar staf (`RecordSubmission`, `DecideSubmission`, writer), dengan database lokal terpisah dan supplier "UJI F0 Supplier".

**Hasil:**
- **Minta barang** 5 bahan bersatuan kg, pcs, porsi, dan L → RFQ P00007 di OBONK SOLO, harga dari biaya Solo, kedatangan 10/12 09.00 WIB. Purchasing mengubah baris kentang menjadi 5.000 g, lalu mengonfirmasi PO.
- **Terima barang** dengan foto, tenderloin datang 18 dari 20 → OSOLO/IN/00004 selesai dengan foto dan catatan. Sisa 2 pcs menjadi kiriman susulan OSOLO/IN/00005.
- **Waste** 2 pcs tenderloin (Rp31.000) langsung masuk sebagai SP/00005. Waste 5 porsi Aus Tenderloin (Rp265.000) ditolak tanpa foto. Dengan foto, input itu ditahan, disetujui, lalu masuk sebagai SP/00006 dengan lampiran dan keterangan pencatat. Tag alasan "Salah masak" dibuat otomatis.
- **Hitung stok** 6 barang, termasuk air mineral yang belum pernah punya stok. Empat barang ditandai, dan setelah disetujui stok Odoo sama persis dengan hitungan. Stok awal air mineral (2,4 L) terbentuk dari hitung ini.
- **Penerimaan dari HP tanpa sinyal yang masuk setelah hitung stok** ditahan, karena dicatat sebelum hitung yang sudah disetujui. Setelah disetujui, hitung berikutnya dikoreksi +2 pcs (stok terbaca 15, dasar 17). Stok akhir 17, bukan 19.
- **Semua input ditulis ulang ke Odoo** seperti retry: tidak ada dokumen ganda, dan stok tidak berubah.

**Temuan:**
- Odoo 20 mencatat penerimaan dalam satuan produk walau baris PO memakai satuan lain (5.000 g → gerakan 5 kg). Koreksi hitung stok (`StockCountBaseline`), yang menambahkan jumlah diterima ke stok produk, jadi aman untuk satuan lain. Kemasan (`uom_ids`) belum diuji, karena impor tidak membuat kemasan.
- Mengubah satuan baris PO lewat API tidak menghitung ulang harga (harga per kg menjadi harga per gram). Layar Odoo menghitung ulang lewat onchange. Ini catatan untuk skrip, bukan untuk alur aplikasi.
- Tidak ada bug aplikasi.

**Belum tercakup:**
- Layar staf dan antrean offline di perangkat (dicakup tes otomatis).
- Server aplikasi staging.
- Waste untuk bahan tanpa stok. Odoo menolaknya (diketahui sejak F0), jadi hitung stok pertama harus disetujui sebelum staf mencatat waste.

**Data uji di staging** (bertanda UJI): P00007, OSOLO/IN/00004–00005, SP/00005–00006, dan stok Solo untuk 6 bahan itu. Hitung stok pertama pilot menimpanya.

**Kesiapan:** alur stok siap secara teknis untuk pilot. Yang menghalangi pemakaian resmi ada di luar kode:
- Odoo 20 belum produksi.
- PO Solo masih dibuat di Odoo 12, padahal Terima barang hanya menampilkan PO Odoo 20.
- Tanpa BoM dan kasir Odoo 20, penjualan tidak mengurangi bahan, sehingga selisih hitung mingguan sama dengan pemakaian.

Stok awal diambil dari hitung stok pertama.

## Alur keuangan dan peralihan Obonk Solo ke Odoo 20 (9 Des 2026)

Prinsip tetap: aplikasi tidak membuat pembukuan sendiri. Setiap input menjadi dokumen Odoo, dan jurnalnya dibuat Odoo.

**Keputusan:**
1. **Satu perusahaan untuk Obonk Solo.** Kasir pindah dari perusahaan POS OBONK SOLO ke OBONK SOLO, sehingga stok, pembelian, penjualan, dan PB1 outlet ada di satu perusahaan. POS OBONK SOLO tidak dipakai lagi. Outlet lain diputuskan saat peralihannya. Aplikasi sudah siap: tanpa perusahaan POS (`odoo_pos_company_id` kosong), sinkron menu, tagihan meja, dan perubahan menu/meja memakai perusahaan operasional. `odoo:sinkron-outlet` mengosongkannya setelah perusahaan POS OBONK SOLO diarsipkan di Odoo.
2. **PT Koki induk, outlet = cabang.** PT Koki adalah perusahaan pengelola. Perusahaan outlet menjadi cabang Odoo: bagan akun, pajak, dan akun bersama milik PT Koki, jurnal kas/bank per cabang. Laporan keuangan dibaca per cabang (= per outlet); gabungan = PT Koki.
3. **Penilaian persediaan perpetual dengan biaya rata-rata (AVCO)** untuk bahan.
4. **Obonk Solo mulai 1 Januari 2027.** Desember 2026 masa transisi; Odoo 12 tetap resmi sampai 31 Desember.

**Cara kerja perpetual di Odoo 20** (berbeda dari Odoo ≤18; namanya "Perpetual (at invoicing)", diatur per perusahaan dan per kategori produk):

| Kejadian | Jurnal |
|---|---|
| Terima barang | Belum ada jurnal. Biaya rata-rata diperbarui dari harga PO |
| Tagihan supplier diposting | Persediaan / Hutang usaha (biaya rata-rata dikoreksi ke harga tagihan) |
| Waste | Beban waste / Persediaan, saat scrap. Butuh akun di lokasi Scrap |
| Hitung stok | Selisih persediaan ↔ Persediaan. Butuh akun di lokasi Inventory adjustment |
| Tutup sesi kasir | Kas / QRIS / Piutang pelanggan pada Pendapatan + PB1 terutang; HPP / Persediaan untuk bahan yang terpakai |

- Gerakan stok hanya dijurnal bila lokasi lawannya punya akun, jadi akun lokasi Scrap dan Inventory adjustment Obonk Solo wajib diisi.
- Barang yang diterima tapi tagihannya belum diposting belum masuk persediaan di buku: tagihan supplier diposting sebelum tutup bulan.
- HPP dari penjualan butuh resep (BoM kit, F3). Sebelum ada resep, penjualan tidak mengurangi bahan, sehingga pemakaian bahan muncul di akun Selisih persediaan saat hitung stok mingguan. Laba rugi bulanan tetap benar bila ada hitung stok di akhir bulan; hanya HPP dan selisih belum terpisah.
- Hitung stok awal 31 Desember memakai akun lawan **saldo awal** (ekuitas), bukan Selisih persediaan, supaya stok awal tidak tercatat sebagai pendapatan. Sesudahnya akun lokasi dikembalikan ke Selisih persediaan.

**Layar laporan keuangan (belum diputuskan).** Odoo Community tidak punya layar Neraca, Laba Rugi, dan Buku Besar. Tiga pilihan:

| | Modul OCA di Odoo | Odoo Enterprise | Laporan baca-saja di aplikasi |
|---|---|---|---|
| Isi | `mis_builder` (Laba Rugi/Neraca dari template), `account_financial_report` (neraca saldo, buku besar, umur hutang) | Laporan lengkap bawaan | Laba Rugi per outlet/bulan, Neraca, neraca saldo, dibaca dari jurnal Odoo yang sudah diposting |
| Siap untuk Odoo 20 | Belum (9 Des 2026): `mis_builder` 20.0 masih `installable: False`, PR migrasi terbuka sejak 30 Sep; `account_financial_report` PR migrasi terbuka sejak 5 Okt | Ya | Dibangun sendiri |
| Biaya | Gratis, pasang di addons server Odoo | Lisensi per pengguna per bulan | Waktu pengembangan |
| Kelemahan | Menunggu rilis, atau memasang kode PR yang belum direview | Biaya; banyak fitur yang tidak dipakai | Kebenaran susunan laporan (pemetaan akun, laba ditahan, tutup tahun) jadi tanggung jawab kode aplikasi; auditor tetap meminta buku besar dari Odoo |

Usulan (diperinci 17 Des 2026 di "Laporan keuangan dan tahapan sesudah 1 Januari"): laporan manajemen baca-saja di aplikasi untuk Januari (Laba Rugi per outlet per bulan, digabung dengan waste, pembatalan, dan nanti food cost), dengan pivot Journal Items Odoo (hak "Show Full Accounting Features"; dikelompokkan per akun dan cabang, bisa diunduh Excel) sebagai neraca saldo resmi untuk finance. Modul OCA dipasang setelah dirilis untuk Odoo 20, untuk Neraca dan buku besar.

**Masa transisi Desember 2026 (Obonk Solo):**
- Odoo 20 produksi disiapkan (server, cadangan harian). Data induk diimpor ulang dengan keputusan final back office, menu Solo final, 45 meja.
- Kasir di OBONK SOLO: lantai dan meja (dipindah dari kasir lama agar kode QR tetap), metode bayar Tunai, QRIS, dan Akun Saldo dengan jurnal OBONK SOLO, daftar harga Solo, PB1 aktif (posisi fiskal "Tanpa PB1" hanya untuk staging).
- Akuntansi: akun Persediaan, Beban waste, Selisih persediaan, HPP, Pendapatan, PB1 terutang, dan Saldo awal; kategori bahan AVCO + perpetual.
- Uji kasir dan aplikasi di staging dengan transaksi tiruan sampai sesi kasir ditutup dan jurnalnya diperiksa finance.
- PO untuk kiriman mulai 1 Januari dibuat di Odoo 20, supaya Terima barang dipakai sejak hari pertama. Kiriman sampai 31 Desember tetap di Odoo 12.
- 31 Desember setelah tutup: hitung stok lewat aplikasi = persediaan awal.
- Saldo awal 1 Januari: modal kas kasir, saldo bank/QRIS, hutang supplier yang masih terbuka di Odoo 12, dan saldo Akun Saldo pelanggan bila ada.
- 1 Januari: kasir Odoo 12 Solo berhenti dipakai; PB1 Januari dihitung dari Odoo 20.

**Uji coba live bertahap (keputusan 14 Des 2026).** Uji coba pindah dari staging ke server produksi baru (VPS Hostinger terpisah): 16 Desember Obonk Solo; 22 Desember Obonk Buaran, Obonk Jatiwaringin, Bebek H. Slamet Buaran, dan Bebek H. Slamet Jatiwaringin; 24 Desember Bebek H. Slamet Kartini (di lapangan disebut Bebek Cirebon); 27 Desember Obonk Bali. Lingkup uji coba hanya pesan lewat QR di meja: tanpa QR Take Away dan ojol, dan tanpa input stok. Selama Desember kasir semua outlet tetap Odoo 12 (Rekap kasir); Odoo 20 produksi menjadi sumber menu, harga, dan meja. Produksi dibangun bersih, tidak disalin dari staging, dengan satu perusahaan per outlet (tanpa perusahaan "POS ..."; untuk outlet selain Solo ini masih bisa diubah finance saat peralihan kasirnya). Berkas dan urutan pasang: `deploy/produksi/README.md`. Yang masih harus ada sebelum tanggal tiap outlet: menu dan daftar harganya di Odoo 20, jumlah mejanya, dan tampilan halaman tamu Bebek H. Slamet.

**Pesan QR selama Desember, kasir tetap Odoo 12 (keputusan 9 Des 2026).** Tamu bisa memesan lewat QR sebelum 1 Januari, sementara tagihan dan pembayaran tetap di kasir Odoo 12 Solo. Aplikasi tidak menulis ke Odoo 12, karena dua alasan:
- **Tagihan meja tidak ada di server.** Kasir Odoo 12 menyimpan tagihan meja yang belum dibayar di browser kasir, dan server baru menerimanya setelah dibayar. Dicek lewat akun baca-saja, 30 hari terakhir kasir POS OBONK SOLO: 0 pesanan draft, 246 sudah dibayar. Akibatnya aplikasi tidak bisa menambah menu ke tagihan meja seperti `sync_from_ui` di Odoo 20.
- **Butuh password user.** Odoo 12 belum punya API key.

Gantinya, kasir menyalin pesanan dari **Rekap kasir**:
1. Back office mematikan "Kirim tagihan ke kasir Odoo" untuk outlet di Meja & QR (`outlets.bills_to_odoo`).
2. Pesanan yang dikonfirmasi selama sakelar mati (`guest_orders.manual_bill`, ditetapkan saat konfirmasi) tampil di rekap per meja, dan tidak pernah dikirim ke tagihan Odoo.
3. Kasir memasukkannya ke meja yang sama di Odoo 12, lalu menekan "Sudah".
4. Porsi yang dibatalkan dapur atau di tagihan (PIN manager) sesudah dimasukkan kembali muncul sebagai "Hapus", sampai kasir menekan "Sudah dihapus".
5. Tab "Sudah dimasukkan" menampilkan pesanan dan total hari ini untuk dicocokkan dengan penjualan kasir saat tutup shift.
6. Obonk Solo dan Senyawa masih punya kasir Odoo 12 sendiri, jadi rekap dipisah menurut stasiun: Kasir Obonk (dapur, bar) dan Kasir Senyawa (barista, pastry). Tiap perangkat kasir mengingat pilihannya, dan total hariannya juga terpisah.

Mulai 1 Januari sakelar dinyalakan di produksi, dan tagihan otomatis masuk ke kasir Odoo 20.

**Di staging (9 Des 2026):**
- **Penilaian perpetual AVCO diterapkan** ke OBONK SOLO (`deploy/odoo-staging/penilaian-perpetual.py`). Akun PT Koki baru (tipe Cost of Revenue, jadi masuk laba kotor): 51000020 Beban Waste Bahan (lokasi Scrap) dan 51000030 Selisih Hitung Stok (lokasi Inventory adjustment). HPP 51000010 dan Persediaan 11300180 dari bagan akun Indonesia sudah terpasang di kategori. Uji di transaksi yang dibatalkan: waste 0,5 kg buncis → Beban Waste Bahan Rp9.150 / Inventory, hitung kurang 0,25 kg → Selisih Hitung Stok / Inventory. Keduanya tercatat atas nama cabang OBONK SOLO walau jurnal stoknya (STJ) milik PT Koki: jurnal bersama PT Koki tetap dilaporkan per cabang.
- Stok uji yang sudah ada sebelum perpetual tidak punya jurnal masuk, sehingga saldo Persediaan staging tidak sama dengan nilai stok. Di produksi penilaian dipasang **sebelum** hitung stok awal, dan hitung awal memakai `SALDO_AWAL=1` (akun lawan 39000000, dikonfirmasi finance).
- **Kasir dipindah** (`deploy/odoo-staging/pindah-kasir-solo.py`, setelah aplikasi 0febf73 terpasang): sesi lama POS OBONK SOLO/00004 ditutup (hanya 2 pesanan batal), kasir baru "POS OBONK SOLO" #5 di OBONK SOLO dengan jurnal penjualan POSS cabang, Tunai/QRIS/Akun Saldo cabang, posisi fiskal "Tanpa PB1" seperti kasir lama; daftar harga dan 45 meja pindah; sesi POS OBONK SOLO/00007 dibuka. Perusahaan lama menjadi "POS OBONK SOLO (tidak dipakai)", tidak diarsipkan karena tagihan uji lama ada di sana. Setelah `odoo:sinkron-outlet` dan `odoo:sinkron-menu`: outlet tanpa perusahaan POS, kasir #5, 45 kode QR sama persis seperti sebelum pindah, 97 menu, `odoo:cek-tagihan` tidak mencatat pembatalan palsu.
- **Uji tagihan lengkap di kasir baru:**
  - **Alur:** lewat kode yang sama dengan layar aplikasi, tamu "UJI Tagihan" memesan Beef Cordon Bleu dan 2 Avocado Float di Meja 45, pesanan dikonfirmasi, lalu keluar dari dapur dan bar. Dua kiriman tagihan bergabung ke satu tagihan meja 260-5-000001 (Rp103.000, PB1 0% karena "Tanpa PB1").
  - **Bayar dan tutup sesi:** dibayar Tunai Rp50.000 + QRIS Rp53.000, lalu sesi POS OBONK SOLO/00007 ditutup.
  - **Jurnal**, semuanya atas nama cabang OBONK SOLO dengan jurnal milik cabang:
    - POSC/2026/00001: Piutang POS Rp103.000 / Sales Rp103.000.
    - TUNAI/2026/00001: kas Tunai Rp50.000 / Piutang POS.
    - PQRIS/2026/00001: Outstanding Receipts Rp53.000 / Piutang POS. QRIS menunggu dicocokkan dengan mutasi rekening.
  - **Tanpa HPP:** menu masih produk tanpa resep, jadi belum ada jurnal HPP.
  - **Aplikasi:** `odoo:cek-tagihan` tidak mencatat apa pun.
- **Temuan dari uji PB1** (transaksi tanpa posisi fiskal yang lalu dibatalkan): pajak "PB1 10%" di staging belum punya akun, sehingga PB1 Rp5.100 tercatat ke **Sales**, bukan ke hutang pajak. Bagan akun juga belum punya akun hutang PB1: yang ada hanya hutang PPh (21210010–21210060) dan VAT Sales 21221010, sedangkan PB1 pajak daerah, bukan PPN. Sebelum 1 Januari, tim keuangan membuat akun kewajiban "Hutang PB1" dan memasangnya di baris pajak PB1 (faktur dan refund), supaya PB1 bulanan per outlet terbaca dari buku.
- **Temuan kas:** sesi kasir dibuka dengan kas awal dari tutup sesi sebelumnya. Uang yang disetor harus dicatat sebagai kas keluar saat tutup sesi; kalau tidak, pembukaan berikutnya mencatat selisih kas. Di staging, sesi 00009 sengaja dibuka dengan 0 setelah uji, sehingga ada koreksi kas Rp50.000 ke akun selisih kas (TUNAI/2026/00002). Data uji ini bukan untuk produksi.
- Temuan: tagihan tetap di perusahaan tempat ia dibuat. Setelah kasir pindah, `odoo:cek-tagihan` tidak lagi melihat 10 baris tagihan uji 8 Desember lewat perusahaan outlet dan akan mencatatnya "dihapus di kasir tanpa persetujuan". Diperbaiki: baris dibaca dengan semua perusahaan user integrasi. Perbaikan ini harus terpasang di aplikasi staging sebelum kasir dipindah.

## Laporan keuangan dan tahapan sesudah 1 Januari (17 Des 2026)

Pertanyaan pemilik: apakah Odoo hanya mencatat jurnal, lalu laporan keuangan dibuat di aplikasi keuangan tersendiri?

**Usulan: Odoo menjadi satu-satunya buku besar. Laporan dibaca dari jurnal Odoo, tidak dibukukan ulang di aplikasi akuntansi lain** (Accurate, Jurnal, Zahir, dan sejenisnya). Alasannya:

- **Sebagian sudah begitu di Odoo 12.** Kasir POS OBONK BALI (dibaca 17 Des) membuat jurnal Kas, QRIS, EDC, dan ojol sendiri, dan rekening tabungan (aset, pajak, sewa, THR) tercatat sebagai jurnal bank. Tetapi sepanjang 2026 perusahaan itu hanya berisi jurnal kasir, tanpa tagihan supplier atau jurnal umum, dan kode akun kas/e-wallet bergaya 1-11101. Bila finance sekarang membukukan sisanya di aplikasi lain atau Excel, usulan ini berarti berhenti melakukannya untuk outlet yang sudah pindah ke Odoo 20. Ini perlu dikonfirmasi ke finance.
- **Jurnal sudah dibuat Odoo dari dokumennya:** tutup kasir (penjualan, PB1, Tunai, QRIS), tagihan supplier, waste, hitung stok, serta kas dan bank. Menyalinnya ke aplikasi lain berarti dua buku yang harus dicocokkan setiap bulan. Selisih yang muncul tidak menjelaskan asalnya.
- **Jejak sampai ke bukti hilang di aplikasi lain.** Di Odoo, angka laporan bisa ditelusuri ke struk kasir, PO, atau foto waste. Aplikasi lain hanya menerima angka ringkas.
- **Persediaan dan HPP hanya ada di Odoo:** persediaan perpetual dan HPP dari resep. Aplikasi lain menerima angka jadi tanpa bisa memeriksanya.
- **Bila akuntan atau konsultan pajak memakai alatnya sendiri,** berikan neraca saldo bulanan per cabang dari Odoo (satu jurnal ringkas per bulan per cabang), bukan sinkron transaksi.

**Dua lapis laporan, satu sumber angka:**

| | Laporan akuntansi (resmi) | Laporan manajemen |
|---|---|---|
| Pembaca | Finance, akuntan, konsultan pajak, bank | Pemilik, manajer area, kepala outlet |
| Isi | Neraca, Laba Rugi, Buku Besar, Neraca Saldo, umur hutang, PB1 per outlet | Laba rugi per outlet per bulan dalam bentuk restoran, food cost %, waste, selisih stok, pembatalan, penjualan per kanal (meja, take away, ojol) |
| Tempat | Odoo | Aplikasi KOKI, baca-saja dari jurnal Odoo yang sudah diposting, digabung dengan data operasional aplikasi |
| Jurnal | Dibuat Odoo | Tidak ada; aplikasi tidak membukukan apa pun |

Susunan laba rugi restoran (penjualan per kanal → HPP, waste, selisih stok → laba kotor → tenaga kerja → biaya operasional outlet → laba outlet sebelum biaya kantor pusat) tidak ada di Odoo Community maupun Enterprise tanpa kustomisasi. Datanya (waste, pembatalan, kanal, nanti food cost per resep) sudah ada di aplikasi. Angka laporan manajemen harus sama dengan neraca saldo Odoo per cabang; ini dicek setiap tutup bulan.

**Layar laporan akuntansi di Odoo Community, status 17 Des 2026:**

- `mis_builder` (Laba Rugi dan Neraca dari template) dan `account_financial_report` (neraca saldo, buku besar, umur hutang) untuk 20.0 masih berupa PR migrasi terbuka: OCA/mis-builder#842 sejak 30 Sep dan OCA/account-financial-reporting#1584 sejak 5 Okt.
- `account_tax_balance` (saldo pajak per periode, berguna untuk PB1) sudah dirilis untuk 20.0 pada 17 Nov. Modul ini butuh `date_range` dari OCA/server-ux.
- Sementara ini neraca saldo dan buku besar diambil dari Journal Items Odoo: dikelompokkan per akun dan cabang, difilter tanggal, lalu diunduh ke Excel. Butuh hak "Show Full Accounting Features".
- Odoo Enterprise tetap pilihan bila nanti ingin semua layar siap pakai: laporan, rekonsiliasi bank otomatis, dan konsolidasi. Enterprise dipasang di database yang sama tanpa migrasi data, dan berbayar per pengguna. Tidak dibutuhkan untuk Januari.

**Diterapkan di produksi (17 Des 2026),** dengan `deploy/produksi/odoo/cek-kesiapan.py` (hanya baca) untuk memeriksa kesiapan per outlet:
- Akun 21230010 Hutang PB1 (kewajiban lancar) terpasang di pajak "PB1 10%", untuk faktur dan refund (`deploy/produksi/odoo/akuntansi.py`). Grup pajak "PB1" membuat struk menulis "PB1". Satu akun untuk semua cabang: baris jurnal kasir membawa cabangnya, jadi PB1 per outlet (= per pemda tempat setor) dibaca per cabang.
- OBONK SOLO memakai persediaan perpetual AVCO. Akun 51000020 Beban Waste Bahan terpasang di lokasi Scrap, dan 51000030 Selisih Hitung Stok di Inventory adjustment.
- Modul tampilan kasir `resto_bridge` dan logo Obonk di empat perusahaan Obonk. Aturan tema diperbaiki: tema berlaku untuk perusahaan "OBONK ..." juga, tidak hanya "POS OBONK ...".
- Odoo produksi belum punya satu pun jurnal atau bahan distok.

**Tahapan F5 Laporan keuangan:**

| Tahap | Kapan | Isi | Selesai bila |
|---|---|---|---|
| **L0** Buku siap | Sebelum 1 Jan (Solo) | Hutang PB1 dan perpetual Solo (sudah), user finance di Odoo, metode bayar lengkap, saldo awal, hitung stok awal. Daftar di `deploy/produksi/README.md` | `cek-kesiapan.py` tanpa BELUM untuk PT Koki dan OBONK SOLO |
| **L1** Neraca saldo dan PB1 | Januari | Halaman back office "Keuangan": neraca saldo per cabang per bulan dan PB1 terutang per outlet, dibaca dari jurnal Odoo yang sudah diposting (reader baru, hanya baca), unduh CSV. Daftar periksa tutup bulan. **Dibangun 17 Des 2026** (lihat di bawah tabel) | Angka sama dengan Journal Items Odoo; PB1 Januari Solo dilaporkan dari sini |
| **L2** Laba rugi manajemen | Februari | Pemetaan akun ke baris laporan restoran (diatur back office), laba rugi per outlet per bulan dengan % penjualan dan pembanding bulan lalu, ditambah waste, selisih stok, dan pembatalan dari aplikasi. **Dibangun 17 Des 2026** (lihat di bawah tabel) | Finance memakainya untuk tutup buku Januari |
| **L3** Food cost | Setelah resep (F3) | Tahap A: buku resep standar per outlet dan dapur pusat, HPP per resep dari biaya bahan Odoo, food cost % per menu, HPP produk dapur pusat (**dibangun 17 Des 2026**, lihat di bawah tabel). Tahap B: food cost teoretis (penjualan × HPP resep) vs aktual (jurnal HPP) per outlet per minggu. Tahap C: resep ditulis ke Odoo sebagai BoM kit | Selisih teoretis–aktual terbaca per minggu |
| **L4** Laporan resmi di Odoo | Setelah OCA 20.0 dirilis (atau Enterprise) | Neraca, Laba Rugi, dan buku besar di Odoo; tutup tahun 2027 | Akuntan menerima laporan dari Odoo |

**L1 yang sudah dibangun (17 Des 2026):** `/keuangan` di back office (gate `decide-submissions`, sama dengan laporan lain).
- Pilih bulan dan cabang: semua cabang, satu outlet, atau kantor pusat (perusahaan induk outlet, mis. PT Koki). Perusahaan yang dibaca hanya perusahaan outlet tenant beserta induknya.
- Neraca saldo per akun: saldo awal, debit, kredit, saldo akhir bulan, dikelompokkan Aset, Kewajiban, Ekuitas, Pendapatan, HPP, Beban. Pendapatan dan beban mulai nol di awal tahun buku; laba rugi tahun sebelumnya tampil sebagai satu baris Ekuitas sampai finance menutup tahun di Odoo. Tanda "Seimbang" bila debit = kredit dan saldo akhir berjumlah nol.
- PB1 per outlet: terutang awal bulan, penjualan kena PB1 (DPP), PB1 dipungut, disetor atau koreksi (jurnal lain di akun Hutang PB1), terutang akhir bulan. Pajak PB1 = pajak penjualan bernama "PB1 …" dengan tarif di atas 0; akun terutang dibaca dari pajak itu.
- Peringatan "belum final": bulan berjalan, jurnal draft di bulan itu, sesi kasir yang belum ditutup (penjualannya belum dijurnal), pajak PB1 tanpa akun hutang, dan outlet yang belum terhubung ke Odoo.
- Unduh CSV neraca saldo (satu neraca saldo per cabang, kredit bertanda minus) dan PB1.
- Odoo dibaca sekali per 5 menit per bulan; "Baca ulang dari Odoo" membaca lagi. Aplikasi tidak menyimpan salinan buku.
- User integrasi yang sudah ada cukup untuk membacanya (dicek di staging dan produksi 17 Des); tidak perlu grup akuntansi tambahan.
- Diuji terhadap staging: neraca saldo Desember OBONK SOLO seimbang, dan sesi kasir POS OBONK SOLO/00009 yang masih terbuka muncul sebagai peringatan. Pajak PB1 staging belum punya akun hutang (`akuntansi.py` baru dipasang di produksi), jadi halaman staging memperingatkannya.
- Yang belum: membandingkan angka Januari Solo dengan Journal Items Odoo produksi bersama finance (syarat selesai L1).

**L2 yang sudah dibangun (17 Des 2026):** tab "Laba rugi" di `/keuangan` (tab pertama) dan halaman "Pemetaan akun" `/keuangan/akun`.
- Susunan: penjualan (penjualan, makanan, minuman, diskon dan retur) → HPP (bahan, minuman, waste, selisih hitung stok) → laba kotor → tenaga kerja (gaji/lembur/bonus; BPJS dan tunjangan) → biaya operasional outlet (sewa; listrik, air, gas, telepon; perlengkapan; perbaikan; pemasaran; biaya bank, MDR, dan komisi ojol; selisih kas; lain) → laba operasional → di luar operasional (penyusutan; pajak; lain-lain) → laba bersih.
- Satu outlet atau kantor pusat: bulan ini di samping bulan lalu, % penjualan, dan perubahannya. Semua cabang: satu kolom per outlet, kantor pusat, dan Jumlah. Kotak ringkas: penjualan bersih, HPP (food cost), tenaga kerja, prime cost (HPP + tenaga kerja), laba operasional.
- Biaya kantor pusat ditampilkan terpisah (usulan keputusan finance 5): laba operasional outlet = sebelum biaya kantor pusat; kolom Jumlah sudah dikurangi biaya kantor pusat. Alokasi ke outlet belum ada.
- Pemetaan bawaan mengikuti kode bagan akun Indonesia di Odoo produksi (102 akun pendapatan dan beban, dibaca 17 Des), lalu jenis akunnya. Back office mengganti baris per akun di "Pemetaan akun"; pemetaan hanya di aplikasi dan berlaku untuk semua bulan. Bila finance memisah akun penjualan makanan dan minuman (keputusan 3), akun barunya cukup dipetakan ke "Penjualan makanan"/"Penjualan minuman".
- "Dicatat di aplikasi bulan ini" per outlet: waste, selisih hitung stok yang disetujui, dan pembatalan, di samping baris waste dan selisih di jurnal Odoo. Odoo hanya menjurnal waste dan selisih untuk outlet perpetual (Solo); outlet lain angkanya hanya di aplikasi.
- Belum: penjualan per kanal (meja, take away, ojol) dari jurnal kasir, food cost per resep (L3), dan alokasi biaya kantor pusat.

**L3 tahap A yang sudah dibangun (17 Des 2026):** back office "Resep & food cost" `/resep` dan "Pencocokan bahan" `/resep/bahan`.
- Sumber: Excel standar resep dari back office (Obonk Solo, Bali, Buaran, Jatiwaringin; satu file Bebek H. Slamet untuk ketiga outlet Bebek; PDF produksi dapur pusat yang disalin ke Excel). `tools/resep/baca_resep.py` membaca blok NO/ITEM/QTY/UNIT (termasuk blok berdampingan), hasil (baris HASIL, "10 PORSI @ 165 GR" di bawah resep, "NASI JERUK (5 PORSI)"), versi side dish lama/baru, dan catatan. `php artisan koki:impor-resep` memasukkannya per outlet atau ke dapur pusat. File Excel dan JSON-nya data bisnis, tidak di-commit.
- Resep disimpan di aplikasi sebagai salinan kerja. Impor ulang mengikuti file (bahan diganti, resep yang hilang dihapus), tetapi pilihan back office per resep tetap: menu, pilihan menu, jenis, versi dipakai, dan hasil.
- HPP = jumlah bahan × biaya produk Odoo di perusahaan outlet (`Product::costFor`); dapur pusat memakai biaya kantor pusat. Satuan resep diubah ke satuan produk (GR → kg, ML → L, PORSI → pcs); gram dianggap sama dengan mililiter dengan catatan. Saus dan olahan outlet dihitung dari resepnya sendiri per satuan hasil; hasil yang belum diisi diperkirakan dari jumlah bahan dan ditandai.
- Bahan dicocokkan otomatis bila namanya sama dengan produk Odoo, atau sama tanpa satuan/ukuran kemasan dan hanya satu produk yang cocok ("JAMUR KANCING GR" = JAMUR KANCING KG). Sisanya dipilih sekali di Pencocokan bahan untuk semua resep dan outlet: produk, olahan, atau "tidak dihitung" (air, es), dengan isi per satuan bila resep memakai butir, ikat, dan sejenisnya.
- Food cost % = HPP per porsi ÷ (harga menu sebelum pajak + tambahan pilihan yang tertulis di resep), hanya untuk resep yang semua bahannya terhitung dan hasilnya per porsi/pcs. Dapur pusat: HPP per satuan produk yang dibuat dibanding biaya produk itu di outlet.
- Hasil pemeriksaan file (17 Des): 196 resep Solo, 195 Bali, 177 Buaran, 289 Jatiwaringin, 95 Bebek, 18 dapur pusat. Bahan yang langsung cocok setelah impor: 70–90% baris di outlet Obonk dan Bebek, 40% di dapur pusat; ±145 nama bahan perlu dipilih back office (terbanyak: MINYAK GORENG ML, SEASONING GR, ES BATU GR, AIR GALON ML, DAUN PISANG PCS).
- Yang perlu diputuskan back office: versi side dish (lama/baru; aplikasi memakai "baru"), hasil saus dan olahan yang belum diisi (±300 resep), satuan dan hasil di PDF dapur pusat (KECAP ASIN "KG 270", BEEF KNORR "gr 0,6", brown sauce "/10 RESEP", tujuh resep tanpa hasil), apakah satu file Bebek berlaku untuk ketiga outlet, dan salah ketik di Excel ("SMALLILLED", "PICANHA METIQUE", "BLACKPAPER SAUCE").
- Belum: tahap B (butuh penjualan kasir Odoo 20, mulai Januari untuk Solo) dan tahap C (butuh impor bahan produksi ke Odoo 20).

**Tutup bulan (finance), mulai Januari 2027:**
1. Semua sesi kasir ditutup. Setoran kas dicatat sebagai kas keluar saat tutup sesi, supaya pembukaan sesi berikutnya tidak mencatat selisih kas.
2. QRIS dan transfer dicocokkan dengan mutasi rekening.
3. Tagihan supplier bulan itu diposting. Barang yang sudah diterima tapi tagihannya belum diposting belum masuk persediaan di buku.
4. Hitung stok akhir bulan disetujui di aplikasi.
5. Biaya di luar Odoo (gaji, sewa, listrik) dijurnal per cabang. Biaya kantor pusat dicatat di PT Koki.
6. Pencairan ojol dicocokkan dengan piutang per platform, dan komisinya dibebankan.
7. PB1 per outlet dilaporkan dan disetor ke pemda masing-masing.
8. Tanggal kunci buku diisi di Odoo.

**Keputusan finance** (sebelum 1 Januari, kecuali disebut lain):
1. **Akun Hutang PB1.** Sudah dipasang 21230010 "Hutang PB1"; kode dan namanya boleh diganti di Odoo.
2. **Metode bayar kasir Solo** selain Tunai, QRIS, dan Akun Saldo. Odoo 12 memakai satu jurnal per alat bayar, masing-masing dengan akunnya sendiri. Contoh POS OBONK BALI (dibaca 17 Des): Kas, QRIS BCA, QRIS BSI, EDC BCA, EDC BSI, GOJEK, GRAB, Shopeefood, Transfer Pusat, dan Akun Saldo. Usulan: kasir Odoo 20 meniru daftar Odoo 12 outlet itu, dengan akun penampung per alat bayar yang dicocokkan saat dana masuk rekening; potongan MDR dan komisi ojol dibebankan saat itu. Tagihan dari QR ojol aplikasi bisa langsung membawa platformnya. Daftar Solo dibaca dari Odoo 12 setelah perusahaan aktif user baca-saja diganti ke POS OBONK SOLO.
3. **Penjualan makanan dan minuman dipisah atau tidak** (akun pendapatan per kategori produk). Usulan: dipisah, supaya food cost dan beverage cost terbaca sendiri. Bisa ditambah kapan saja, tetapi paling rapi mulai 1 Januari.
4. **Gaji dan biaya lain di luar Odoo:** siapa yang menjurnal, dan per cabang.
5. **Biaya kantor pusat** dialokasikan ke outlet di laporan manajemen, atau ditampilkan terpisah. Usulan: terpisah, dengan laba outlet sebelum biaya pusat.
6. **Format yang diminta akuntan atau konsultan pajak** (Februari).
7. **Kode akun kas dan bank.** Odoo 12 memakai kode sendiri (mis. 1-11101 Kas Kecil, 1-11104 E-Wallet - Gojek, 1-11210 BCA - Tabungan Pajak), sedangkan Odoo 20 memakai bagan akun Indonesia 8 digit (11110002 Tunai, 11120005 QRIS). Pilihannya: kode Odoo 20 apa adanya, atau kode akun kas dan bank diganti mengikuti Odoo 12 supaya finance tidak belajar ulang.

**Urutan sesudah 1 Januari (usulan):**
1. **Januari:** Obonk Solo berjalan di Odoo 20, lalu L1.
2. **Februari:** tutup buku Januari dengan L1 dan Journal Items, lalu L2. Resep (F3) untuk menu terlaris Solo dulu.
3. **Mulai Maret:** outlet lain pindah kasir ke Odoo 20 satu per satu, setelah Solo stabil sebulan. Setiap outlet mengulang L0 untuk cabangnya. Outlet yang harganya sudah termasuk PB1 butuh pajak PB1 "termasuk harga" lebih dulu.

## Keputusan struktur perusahaan Odoo 20 (14 Nov 2026)

**Diubah 9 Des 2026:** Obonk Solo tidak memakai perusahaan POS terpisah (lihat "Alur keuangan dan peralihan Obonk Solo").

Sumber: ekspor hanya-baca Odoo 12 (`php artisan odoo12:ekspor`), 15 perusahaan di bawah PT KOKI.

1. **Pola Odoo 12 dipertahankan**: satu perusahaan operasional per outlet (gudang, stok, pembelian, HPP) dan, bila ada, satu perusahaan "POS …" untuk penjualan kasir. Pemisahan POS untuk keperluan pajak. Perusahaan atau kasir POS yang sudah tidak dipakai tidak dibuat lagi.
2. **Bebek H. Slamet ikut masuk** ke Odoo 20 dan aplikasi (brand kedua di tenant PT Koki).
3. **Obonk Batam sudah tutup**: perusahaan, gudang, dan kasirnya tidak diimpor.

Usulan daftar perusahaan Odoo 20 (14):

| Brand | Operasional | Penjualan (pajak) |
|---|---|---|
| — | PT KOKI (induk) | — |
| Obonk | Obonk Solo, Obonk Bali, Obonk Buaran, Obonk Jatiwaringin | POS Obonk Solo, POS Obonk Bali, POS Obonk Buaran, POS Obonk Jatiwaringin |
| Bebek H. Slamet | Bebek Jatiwaringin, Bebek Buaran, Bebek Kartini | POS Bebek Jatiwaringin, POS Bebek Kartini |

Tidak dibuat ulang: Obonk Batam beserta kasirnya, kasir "Shop" (PT KOKI, terakhir dipakai Juni 2021), kasir "OBONK BUARAN" di perusahaan operasional (nonaktif; digantikan POS Obonk Buaran). Perlu dikonfirmasi finance: Bebek Buaran berjualan lewat kasir "POS BEBEK H.SLAMET RAWAMANGUN" di perusahaan operasionalnya (tanpa perusahaan POS terpisah), dan kasir "POS BEBEK H.SLAMET KARTINI (BACKDATE)" untuk input mundur.

Temuan lain dari Odoo 12:

- Produk dipakai bersama (perusahaan PT KOKI), tetapi **HPP disimpan per perusahaan** dan berbeda antar outlet. Dibaca dengan konteks `force_company` tanpa mengubah user.
- Harga beli per supplier, order POS, dan sesi POS hanya terlihat oleh perusahaan yang sama persis. Untuk membacanya per outlet, perusahaan aktif user read-only harus diganti per outlet.
- Hampir semua bahan bersatuan "PCS" dengan ukuran di nama produk (mis. "PICANHA 160 gr", "BUNCIS KG"). Tidak ada kode internal produk. Odoo 12 tidak memakai BoM; resep untuk BoM kit di Odoo 20 dicari dari `obonk-dashboard` (`menu_resep`).

Dampak ke aplikasi (sudah dibangun 14 Nov 2026): outlet menyimpan perusahaan Odoo, perusahaan POS, gudang, lokasi stok, dan lokasi scrap (`php artisan odoo:sinkron-outlet`); setiap panggilan JSON-2 membawa `allowed_company_ids`; user integrasi punya akses ke semua perusahaan.

Staging (14 Nov 2026): 14 perusahaan dan gudangnya dibuat dengan kode Odoo 12 (OSOLO, OBALI, OBUAR, OJATI, BJATI, BBUAR, BKART, POSL, POBL, POBR, POJT, PBJT, PBKR). Uji dari aplikasi: waste UJI F0 Tenderloin untuk Obonk Solo masuk sebagai SP/00001 dan SP/00002 di perusahaan OBONK SOLO, stok 5 → 4,7 → 4,5 kg.

Catatan Odoo 20: `res.company.scrap_location_id` dihitung sebagai lokasi "inventory" pertama perusahaan, yaitu "Inventory adjustment", bukan lokasi bernama "Scrap". Aplikasi sengaja memakai lokasi "Scrap" agar waste terpisah dari selisih opname. Odoo 20 juga tidak membuat gudang otomatis saat perusahaan baru dibuat.
