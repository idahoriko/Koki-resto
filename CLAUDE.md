# KOKI Resto: lapisan input untuk Odoo

Aplikasi input sederhana untuk staf outlet (HP dan tablet dapur bersama) dan back office PT Koki (brand Obonk Steak & Ribs dan Bebek H. Slamet). **Odoo tetap sistem resmi** untuk stok, pembelian, akuntansi, dan laporan. Aplikasi ini hanya formulir yang lebih mudah, antrean pengiriman, dan alur persetujuan.

Baca dulu: `docs/rencana-lapisan-input-odoo.md` (lingkup, tahapan F0–F4, keputusan) dan `prototype/obonk-app.html` (tampilan yang sudah disepakati: HP layout A, tablet layout C, back office D + E).

## Stack

Laravel 12, Inertia + Vue 3 + TypeScript, Tailwind (shadcn-vue), Pest. SQLite untuk lokal dan tes; PostgreSQL untuk staging dan produksi.

## Aturan yang tidak boleh dilanggar

1. **Setiap tabel milik tenant memakai trait `App\Tenancy\BelongsToTenant`** dan kolom `tenant_id`. Scope gagal tertutup: tanpa tenant di konteks, query mengembalikan kosong. `withoutTenancy()` hanya untuk job dan kode admin platform, dan harus di-scope ulang secara manual.
2. **Validasi id dari klien lewat query yang ter-scope** (misalnya `Outlet::whereKey($id)->exists()`), jangan dengan rule `exists:` mentah yang menembus tenant.
3. **Semua komunikasi ke Odoo lewat `App\Odoo\OdooGateway`** dan writer di `app/Odoo/Writers`. Jangan memanggil HTTP Odoo dari controller, model, atau job secara langsung.
4. **Writer harus idempoten.** Cari dokumen yang sudah ada lewat `config('odoo.ref_field')` = `APP:<submission uuid>` sebelum membuat yang baru.
5. **Input dari perangkat selalu membawa `client_ref`.** Simpan dulu sebagai `Submission`, lalu kirim ke Odoo lewat job `PushSubmissionToOdoo`. Jangan menulis ke Odoo di dalam request HTTP.
6. **Harga, nilai, dan ambang dihitung di server**, bukan dipercaya dari klien.
7. **Jangan mengubah alur standar Odoo.** Jika butuh field tambahan, catat untuk modul kecil `resto_bridge` atau field Studio.
8. Teks antarmuka dalam **bahasa Indonesia** sehari-hari untuk staf; hindari istilah teknis Odoo di layar staf.

## Setiap perubahan

- Tulis atau perbarui tes Pest lebih dulu untuk perilaku yang menyentuh tenant, uang, stok, atau pengiriman ke Odoo.
- Tes isolasi tenant ada di `tests/Feature/Tenancy`. Setiap model atau endpoint baru milik tenant menambah tes negatif di sana.
- Jalankan `php artisan test` dan `vendor/bin/pint` sebelum selesai.
- Satu fitur per branch dan per sesi.

## Perintah

```bash
composer install && npm install
php artisan migrate:fresh --seed   # data contoh PT Koki, dua outlet Obonk
composer run dev                   # server, queue worker, dan Vite
php artisan test
npm run test:js                    # tes unit front-end (vitest), mis. antrean perangkat
```

## Peta kode

- `app/Tenancy/`: konteks tenant, scope, dan trait.
- `app/Models/`: Tenant, Outlet, StaffMember, Device, Product, ExpectedReceipt, Supplier, Submission, User.
- `app/Submissions/`: tipe dan status input, serta `RecordSubmission` (simpan, tahan untuk persetujuan, atau antrekan).
- `app/Odoo/`: gateway (`FakeOdooGateway` untuk lokal/tes; `phpunit.xml` mengunci tes ke `ODOO_DRIVER=fake` walau `.env` lokal menunjuk staging, `Json2OdooGateway` untuk Odoo 20, `JsonRpcOdooGateway` lama untuk Odoo ≤18) dan writer per jenis dokumen. Target Odoo 20: lihat "Temuan F0" di dokumen rencana sebelum menulis writer (mis. `stock.scrap` sudah tidak ada).
- `php artisan odoo:uji-f0`: uji empat panggilan inti ke Odoo staging.
- Multi-perusahaan Odoo 20 (pola Odoo 12): outlet menyimpan `odoo_company_id`, `odoo_pos_company_id`, gudang, lokasi stok, dan lokasi "Scrap". Isi lewat `php artisan odoo:sinkron-outlet` (dicocokkan lewat nama). Setiap writer wajib memakai `companyContext()` (`allowed_company_ids`); outlet tanpa perusahaan ditolak.
- `app/Odoo/Legacy/`: pembaca **Odoo 12 lama** (sumber migrasi data induk, bukan Odoo target), hanya-baca: method selain baca ditolak di kode. Satu-satunya pengecualian aturan 3. `php artisan odoo12:ekspor --cek` mengecek hak baca, `php artisan odoo12:ekspor` menyimpan CSV ke `storage/app/private/odoo12/` (diabaikan git; berisi data bisnis, jangan di-commit).
- `tools/odoo12/buat_rekomendasi.py <folder ekspor>` (Python 3 + openpyxl): membuat Excel rekomendasi pembersihan data untuk back office di folder ekspor yang sama.
- Impor data induk ke Odoo 20, dua langkah:
  1. `tools/odoo12/rencana_impor.py <folder ekspor>` (aturan bersama di `tools/odoo12/aturan.py`) membuat `<folder>/impor-odoo20/` (CSV + `laporan.md`) dari Excel rekomendasi. Keputusan back office dipakai bila diisi; selain itu rekomendasi.
  2. `php artisan odoo:impor-data-induk <folder> [--jalankan]` (`App\Odoo\Import\MasterDataImport`) menulis satuan, kategori (di bawah "Bahan"), bahan distok, biaya per perusahaan, supplier, dan harga supplier.

  Cara kerja perintah impor:
  - Memakai method `load` Odoo dengan external ID `__import__.koki12_*`. Menjalankan ulang berarti memperbarui, dan satuan produk yang sudah ada tidak diubah.
  - Biaya dan harga Odoo 12 (per PCS) dibagi `factor` (isi satuan baru per PCS).
  - Menulis butuh `ODOO_ADMIN_API_KEY` (key admin sementara, binding `odoo.admin`); tanpa key itu hanya uji kering.
  - Tahap ini tanpa menu, BoM, perlengkapan, dan stok awal. Stok awal diambil dari hitung stok pertama lewat aplikasi.
- `deploy/odoo-staging/`: Odoo 20 staging di VPS (project Docker `koki-odoo`).
- `deploy/app-staging/`: aplikasi ini di VPS yang sama (project Docker `koki-app`: web, worker antrean, penjadwal, PostgreSQL), di belakang Traefik project n8n. `deploy.sh user@host [commit]` mengirim `git archive` satu commit lalu build di VPS; `.env` server ada di `/opt/koki-resto/.env`. Aplikasi mempercayai header proxy hanya dari alamat privat (`bootstrap/app.php`). Tidak ada pendaftaran akun lewat web: akun dibuat `php artisan koki:siapkan` (PT Koki, 7 outlet, akun back office dengan password acak sekali tampil) dan staf lewat `php artisan koki:staf` (PIN acak). **Seeder hanya untuk lokal**: berisi password dan PIN contoh.
- `app/Jobs/PushSubmissionToOdoo.php`: pengiriman dengan retry dan backoff.
- Layar staf (`/staf`, `app/Http/Controllers/Staff`, `resources/js/pages/staf`): perangkat dikenali dari cookie `koki_device` hasil kode pemasangan (`ResolveStaffDevice`), staf masuk dengan PIN (`EnsureStaffSignedIn`). Jenis perangkat (`Device::KINDS`): `phone`; `tablet` bersama, terkunci lagi setelah setiap input; `station` layar service station, masuk sekali per shift (`staff.idle_minutes.station` 720 menit) dan langsung ke `/staf/pesanan`; `kitchen`/`bar` layar dapur/bar, juga sekali per shift, langsung ke `/staf/layar/dapur` atau `/staf/layar/bar` (`Device::displayStation()`). Tenant dan outlet selalu diambil dari perangkat, tidak pernah dari browser.
- Mode offline fase 1 (Catat waste, Terima barang): simpan selalu lewat antrean perangkat `resources/js/lib/outbox.ts` (IndexedDB, foto sebagai Blob), dikirim lagi oleh `useOutbox` di `StaffLayout` (saat halaman dibuka, event `online`, tiap 30 detik), berurutan dan berhenti di item pertama yang tanpa sinyal. Item membawa **kartu staf** (`App\Staff\StaffPass`, HMAC: perangkat, staf, waktu masuk, sidik `pin_hash`; berlaku `config('staff.pass_hours')`) di header `X-Staff-Pass`: `EnsureStaffSignedIn` memakai kartu saja untuk POST itu (sesi diabaikan), jadi input terlambat tercatat atas nama pencatatnya walau tablet sudah dipakai orang lain. `age_seconds` dari jam perangkat → `submissions.recorded_at` (tidak sebelum staf masuk). JSON: `{client_ref, status, notice, locked}`; tablet hanya dikunci bila staf di sesi = pencatat (`Concerns\AnswersSave`). 419 → `GET /staf/sinyal` lalu kirim ulang. Tablet yang menyimpan tanpa sinyal menutup layar (`lib/staffLock.ts`) sampai staf keluar. Hitung stok dan Minta barang tetap memakai draf dan butuh sinyal saat dikirim. Urutan hitung stok (`StockCountBaseline`) memakai `recorded_at`; input waste/terima yang dicatat sebelum hitung stok yang **sudah disetujui** ditahan dengan `before_count` (`RecordSubmission`), dan penerimaan yang ditolak dikembalikan ke daftar (`DecideSubmission`). Belum ada cache halaman (service worker): form harus sudah terbuka sebelum sinyal hilang.
- Back office `/dashboard` "Hari ini" (layout D, `App\BackOffice\OutletOverview`; `/` diarahkan ke sini). Kartu per outlet memuat:
  - waste hari ini dan minggu ini, menurut `recorded_at` dengan batas hari WIB;
  - status hitung stok minggu ini, beserta selisih bertanda terbesar dari hitung yang **sudah disetujui** (payload hitung yang ditahan belum digeser oleh `StockCountBaseline`);
  - kiriman hari ini dan yang terlambat (`ExpectedReceipt` terbuka);
  - input gagal.

  Di bawah kartu ada daftar "Perlu perhatian":
  - input `failed`: **Kirim ulang** lewat `App\Submissions\RetrySubmission`, `POST /input/{id}/kirim-ulang`, gate `decide-submissions`;
  - input `held`: **Buka** → `/persetujuan?pilih=<id>`;
  - kiriman terlambat;
  - kiriman beda dari pesanan selama 7 hari terakhir (pemberitahuan selisih untuk purchasing).

  Food cost belum ada. Menu Persetujuan menampilkan jumlah input yang ditahan (shared prop `heldCount`).
- Back office `/perangkat`: daftarkan HP/tablet, buat kode pemasangan, cabut akses.
- Back office `/persetujuan` (layout E): input `held` disetujui (→ `pending`, job dikirim) atau ditolak dengan alasan (→ `rejected`) lewat `App\Submissions\DecideSubmission`, dengan baris dikunci agar tidak diputuskan dua kali. Hak akses lewat gate `decide-submissions` (role `back_office`/`admin`). Keputusan tercatat di `decided_by`, `decided_at`, `decision_note`.
- Waktu disimpan UTC; tampilan dan batas "hari ini"/"minggu ini" memakai `config('app.display_timezone')` (WIB).
- `Product`: salinan lokal produk Odoo yang distok (`is_storable`), diisi `php artisan odoo:sinkron-produk` (terjadwal tiap jam). Menyimpan satuan, kategori, `purchasable`, perusahaan outlet yang boleh memakainya (`odoo_company_ids`, scope `availableTo($outlet)`; null = semua, seperti data seeder), dan biaya per perusahaan (`costs`), karena `standard_price` Odoo berbeda per perusahaan. `costFor($outlet)` memakai biaya perusahaan outlet, atau `unit_cost` sebagai cadangan (biaya perusahaan induk, atau rata-rata biaya outlet). Nilai waste, selisih hitung, dan perkiraan minta barang dihitung di `RecordSubmission` dengan biaya outlet ini. Layar staf hanya menampilkan produk aktif yang boleh dipakai outlet (minta barang: hanya yang `purchasable`). Produk yang hilang dari Odoo dinonaktifkan, tidak dihapus.
- Catat waste (`/staf/waste`): nilai dihitung di server dari biaya outlet. Di atas `config('odoo.waste_photo_threshold')` (Rp100.000) foto bahan wajib; di atas `waste_approval_threshold` (Rp250.000) input ditahan untuk persetujuan. Foto disimpan privat seperti foto surat jalan (`tenants/<id>/waste/`, nama = hash `client_ref`, komponen `resources/js/components/staf/PhotoField.vue`). `RecordSubmission` hanya menerima `photo_path` di folder tenant outlet itu, dan `/submissions` (JSON) mengabaikan `photo_path` dari klien. `WasteWriter` memberi gerakan scrap tag alasan (`stock.scrap.reason.tag`, dicari lewat nama, dibuat sekali bila back office belum membuatnya) dan melampirkan foto ke `stock.move` sebelum `action_scrap`; gerakan scrap tidak punya chatter, jadi siapa, kapan, dan catatan staf ditulis di deskripsi lampiran. Back office melihat foto di layar persetujuan (`/persetujuan/{id}/foto`, gate `decide-submissions`).
- Terima barang (`/staf/terima`): `ExpectedReceipt` = salinan penerimaan Odoo yang masih terbuka per outlet (picking masuk dari PO terkonfirmasi), diisi `php artisan odoo:sinkron-penerimaan` (terjadwal tiap 5 menit, butuh `schedule:run`). Produk dan jumlah pesanan diambil dari salinan ini; dari perangkat hanya jumlah diterima dan foto surat jalan (wajib, disimpan privat di `config('staff.photo_disk')`). Satu kiriman hanya bisa dicatat sekali (`submission_id`, diklaim dalam transaksi). `ReceiptWriter` melampirkan foto, menulis catatan audit bertanda `APP:<uuid>` di Notes (bukan `origin`, yang berisi nomor PO), mengisi jumlah per baris, lalu `button_validate` dengan `skip_backorder`, sehingga kekurangan menjadi kiriman susulan.
- Hitung stok (`/staf/hitung`): hitung buta, staf tidak melihat stok Odoo maupun biaya. Barang yang dikosongkan tidak diubah. Draf hitungan disimpan di `localStorage` perangkat (beserta `client_ref`) karena tablet terkunci setelah 3 menit, dan dihapus hanya bila flash `saved` sama dengan `client_ref`-nya. Input ditahan (`held`); job `SnapshotStockCount` membaca stok Odoo saat itu lewat `App\Odoo\Readers\OutletStock` dan `StockCountDifferences` menghitung selisih, nilai, dan tanda (> `config('odoo.count_flag_percent')`). Persetujuan ditolak sebelum stok terbaca. `StockCountWriter` menerapkan **selisih** di atas stok Odoo saat disetujui (bukan angka mutlak), sehingga penjualan setelah jam hitung tetap terhitung; gerakannya ber-`inventory_name` "Hitung stok APP:<uuid>" untuk idempotensi. `App\Submissions\StockCountBaseline` (temuan pilot 21 Nov 2026: waste ditahan terpotong dua kali): hitung stok baru bisa disetujui setelah semua waste, terima barang, dan hitung stok outlet itu yang dicatat **sebelum** jam hitung sudah terkirim atau ditolak; saat disetujui, stok pembanding digeser dari bacaan Odoo (`snapshot_qty`) ke "Odoo dengan semua input sebelum hitung dan tanpa input sesudahnya", memakai `snapshot_sent_ids` (input yang sudah ada di Odoo saat stok dibaca; `SnapshotStockCount` membaca ulang bila ada input outlet yang sedang dikirim).
- Minta barang (`/staf/minta`): staf memilih barang, jumlah (dalam satuan produk), dan tanggal dibutuhkan (hari ini sampai 30 hari, dihitung WIB di server). Draf disimpan di perangkat lewat `resources/js/lib/draft.ts` (sama dengan hitung stok). Input selalu ditahan; perkiraan nilai dihitung dari biaya produk. Saat menyetujui, purchasing memilih supplier dari tabel `suppliers` (salinan `res.partner` dengan `supplier_rank > 0`, diisi `php artisan odoo:sinkron-supplier`, terjadwal tiap jam). Sinkron membaca per perusahaan outlet sehingga aturan multi-perusahaan Odoo menentukan supplier mana yang boleh dipakai outlet mana (`odoo_company_ids`, `Supplier::forOutlet`). `PurchaseRequestWriter` membuat RFQ draft di perusahaan outlet dengan `date_planned` per baris (09.00 WIB) dan menulis siapa yang meminta/menyetujui serta catatan staf sebagai **catatan internal** di chatter (`message_post`, `mail.mt_note`), bukan di field `note` yang tercetak untuk supplier. Purchasing mengonfirmasi RFQ di Odoo; penerimaannya lalu muncul di Terima barang.
- POS restoran / QR order (tahap P1 menu & meja, P2 pesan dari meja, P3 service station, P4 layar dapur & bar, P5 tagihan ke kasir). Keputusan 30 Nov 2026: tagihan, pembayaran, dan pajak tetap di kasir **Odoo POS Restaurant**; aplikasi mengisi yang tidak ada di Odoo Community: QR order dengan konfirmasi service station, dan layar dapur/bar.
  - `php artisan odoo:sinkron-menu` (`App\Odoo\Sync\SyncMenu`, terjadwal tiap 15 menit; tombol "Sinkron dari Odoo" lewat job `SyncMenuForTenant`). Per outlet dibaca kasir mode restoran (`pos.config`) di perusahaan POS outlet, disimpan di `outlets.odoo_pos_config_id` dan `pos_tax_included`. Yang disalin:
    - `menu_categories`: kategori POS dengan `station` dapur/bar. Minuman otomatis ke bar; pilihan back office (`station_set_by_user`) tidak ditimpa.
    - `menu_items` per outlet, dengan `description` dari `public_description` Odoo (cadangan `description_sale`), teks polos. `price` dari daftar harga kasir (harga tetap, diskon/surcharge dari harga jual; aturan lain memunculkan peringatan dan memakai harga jual). `display_price` dengan atau tanpa pajak seperti kasir (pajak persen saja). Pilihan tanpa varian menyimpan id `product.template.attribute.value` untuk baris pesanan nanti.
    - `dining_tables`: meja aktif dengan `qr_code` acak 12 karakter, unik lintas tenant, tidak berubah saat sinkron.
    - Paket (combo) dan varian dinamis dilewati dengan peringatan; produk tanpa kategori POS (service fee, tip) diabaikan. Yang hilang dari Odoo dinonaktifkan; jawaban kosong mempertahankan data. Peringatan sinkron terakhir disimpan di cache dan tampil di back office.
  - Back office `/menu` (layar per kategori) dan `/meja` (daftar meja, `/meja/cetak` kartu QR A4 dibuat di browser dengan paket `qrcode`, `POST /meja/{id}/ganti-kode`). Mengubah butuh gate `manage-menu`; menu, harga, dan meja sendiri diubah di Odoo.
  - Pelanggan `/m/{kode}` (`CustomerMenuController`, publik, throttle 60/menit): meja dicari lewat `DiningTable::fromQrCode` (tanpa tenancy), lalu tenant diambil dari meja. Kode asing atau meja nonaktif → `pesan/TidakDitemukan` (404).
    - Tampilan mengikuti brand outlet (`App\Support\BrandTheme`, prop `theme`): `obonk` meniru e-menu cetak Obonk (merah bata bertekstur kertas, krem, emas, huruf League Spartan dari fonts.bunny.net, aset di `public/brand/obonk/`); brand lain memakai warna KOKI. Harga di daftar menu dalam ribuan seperti e-menu, di keranjang dan pesanan dalam rupiah penuh.
    - P2 pesan dari meja hanya bila outlet membuka `outlets.qr_ordering` (default mati; sakelar di `/meja`, `PATCH /meja/pesan-qr/{outlet}`, gate `manage-menu`). Selama mati, QR hanya menampilkan menu.
    - Pelanggan memesan lewat internet apa saja (data seluler atau Wi-Fi). Bila back office mengisi lokasi outlet (`outlets.latitude/longitude`, radius `order_radius_m` atau `config('ordering.radius_m')` 150 m; `PATCH /meja/lokasi/{outlet}`, koordinat seperti Google Maps), HP mengirim lokasinya saat kirim pesanan (`resources/js/lib/position.ts`) dan `PlaceGuestOrder` menolak di luar radius. Sebagian ketidakpastian GPS dihitung untuk tamu (`accuracy_credit_m` 100 m); bacaan lebih kasar dari `max_accuracy_m` (1 km) ditolak. Yang disimpan hanya `distance_m` dan `location_accuracy_m`, bukan koordinat. Lokasi HP bisa dipalsukan; ini penyaring pesanan dari luar outlet, konfirmasi service station tetap perlu.
    - Keranjang di HP per meja (`resources/js/lib/guestCart.ts`, localStorage, 6 jam, dicocokkan ulang dengan menu saat dibuka). `client_ref` dibuat saat kirim dan dibuang setiap kali keranjang berubah, jadi kirim ulang tidak membawa perubahan.
    - `POST /m/{kode}/pesan` (`GuestOrderController`, `App\Ordering\PlaceGuestOrder`, rate limit `guest-order` 10/menit per alamat + meja): dari HP hanya menu, jumlah (1–20), id pilihan, dan catatan (≤200). Nama dan harga dari `menu_items` saat itu. Pilihan satu-nilai wajib tepat satu, pilihan multi bebas, nilai yang tidak dimiliki menu ditolak. `client_ref` yang sama dari meja yang sama mengembalikan pesanan yang sudah ada; dari meja lain ditolak.
    - `guest_orders` (status `waiting`, `item_count`, `total`) dan `guest_order_lines` (`odoo_product_id`, `uuid` sendiri untuk `sync_from_ui` nanti, `price` sebelum pajak dan `display_price` per unit termasuk pilihan, `options` dengan `value_id`, `note`).
    - Status `GET /m/{kode}/pesanan/{ref}` (`pesan/Pesanan.vue`, `usePoll` 5 detik, rate limit `guest-order-status` 30/menit per alamat + pesanan): hanya lewat QR meja pesanan itu. Status berhenti diperiksa bila pesanan ditolak.
    - Service station `/staf/pesanan` (`Staff\GuestOrderController`, `staf/Pesanan.vue`, perangkat `station` atau HP/tablet staf lewat beranda "Pesanan meja"; `usePoll` 4 detik, bunyi Web Audio setelah "Nyalakan suara", layar dijaga menyala dengan Wake Lock). Pesanan `waiting` outlet perangkat, terlama dulu. `App\Ordering\DecideGuestOrder` mengunci baris lalu:
      - konfirmasi → `confirmed`, boleh mengurangi porsi per baris (tidak menambah; 0 menghapus baris; `ordered_qty` menyimpan pesanan tamu, `total`/`item_count` dihitung ulang);
      - tolak → `rejected` dengan alasan (`decision_note`) yang dibaca tamu.

      Keduanya mencatat `decided_by` (staf) dan `decided_at`; pesanan yang sudah diputuskan tidak bisa diputuskan lagi. Hanya pesanan `confirmed` yang nanti masuk dapur (P4).
    - Layar dapur & bar `/staf/layar/{dapur|bar}` (`Staff\KitchenDisplayController`, `staf/Layar.vue`, polling 4 detik dan bunyi seperti service station). Setiap baris pesanan menyimpan `station` dari kategori menunya saat dipesan (`PlaceGuestOrder`; kategori yang dipindah kemudian tidak memindahkan pesanan lama). Layar menampilkan baris pesanan `confirmed` untuk stasiun itu yang belum keluar, per meja, terlama dulu, dengan timer sejak dikonfirmasi (kuning ≥10 menit, merah ≥20). "Keluar" per menu atau "Semua keluar" mengisi `prepared_at`/`prepared_by`; dalam `UNDO_MINUTES` (30) bisa "Kembalikan". `prepared_at` inilah yang dikirim P5 ke tagihan meja. HP tamu menampilkan menu yang sudah keluar, dan service station menampilkan "x/y keluar".
    - Tagihan ke kasir (P5). "Keluar" di layar dapur/bar membuat satu Submission `table_bill` per pesanan (payload meja, ringkasan, `line_ids`; baris diberi `bill_submission_id`), dikirim `PushSubmissionToOdoo` setelah `config('ordering.bill_delay_seconds')` (120 detik). Outlet tanpa `odoo_pos_config_id` tidak membuat tagihan.
      - Selama belum terkirim (`pending`/`failed`), "Kembalikan" membatalkannya (`rejected`). Setelah `billed_at` terisi, menu dihapus di kasir.
      - `App\Odoo\Writers\TableBillWriter` memakai `pos.order.sync_from_ui`. Urutannya: (1) cari sesi `opened` kasir outlet, tanpa sesi job gagal dengan pesan jelas lalu dicoba ulang/tampil di back office; (2) baris yang `uuid`-nya sudah ada di Odoo (tagihan mana pun, termasuk yang sudah dibayar) ditandai terkirim dan tidak dikirim lagi, ini pengganti `APP:<uuid>` untuk aturan 4; (3) cari tagihan draft meja itu; (4) kirim baris baru dengan `price_unit` sebelum pajak termasuk pilihan, `tax_ids`, `attribute_value_ids`, `note` tamu, `uuid` baris aplikasi.
      - Odoo menulis total pesanan apa adanya, jadi `amount_total`/`amount_tax` = baris tagihan yang sudah ada + baris baru. Jangan memakai `recompute_prices` dari pos_self_order: semua baris dihargai ulang dan diskon kasir hilang. Odoo menghitung ulang total dari baris saat tagihan dibayar.
      - Hasil: `billed_at`, `odoo_order_id`, `odoo_line_id` di baris, `pos.order` + `pos_reference` di Submission.
      - Kegagalan tampil di "Perlu perhatian" sebagai "Tagihan Meja N · …" dengan Kirim ulang. Layar dapur menandai "Masuk tagihan".
    - Menu habis: `POST /staf/menu/{id}/habis` mengisi `menu_items.sold_out_until` = akhir hari WIB. Halaman pelanggan menampilkan "Habis", keranjang membuangnya, dan `PlaceGuestOrder` menolaknya; besok tersedia lagi sendiri.
  - Odoo staging: `deploy/odoo-staging/pos-uji.py` (kasir POS OBONK SOLO, 10 meja, menu UJI). `deploy/odoo-staging/logo-obonk.py` memasang logo Obonk di perusahaan POS OBONK (struk dan layar kasir); Odoo 20 menulis kolom gambar lewat `odoo.tools.binary.BinaryBytes`, bukan base64. Temuan untuk tahap tagihan: `pos.order.sync_from_ui` (publik) menggabungkan pesanan draft ber-`table_id` ke tagihan terbuka meja itu, baris ber-`uuid` sama menjadi update, dan layar kasir diberi tahu. Butuh sesi kasir terbuka, dan Odoo tidak boleh punya printer dapur.
- Layar outlet memakai brand outlet, bukan PT Koki. `ResolveStaffDevice` membagikan `outletBrand` (`BrandTheme`): layar staf (`StaffLayout`, termasuk service station dan nanti layar dapur) menampilkan logo Obonk di header merah Obonk; brand tanpa logo cukup namanya. Halaman pelanggan dan layar staf tidak memakai logo KOKI, dan judul tab di `/m` dan `/staf` tanpa "KOKI Resto". Logo KOKI hanya di back office.
- `public/brand/obonk/`: logo Obonk (putih dan merah) dan emblem api emas, dipotong dari e-menu Obonk Solo 2025 (PNG transparan). Warna e-menu: merah `#B83230`, emas `#E4B77B`, krem `#F5F1EA`.
- `public/brand/koki/`: logo resmi KOKI. Warna: arang `#1F1C1A`, api `#E04E1B`, bara `#F2B33D`, kertas `#FAFAF7`.

## Belum dibangun

- POS restoran tahap berikutnya: P6 pilot Obonk Solo. Belum ada kabar balik dari kasir: aplikasi tidak tahu tagihan sudah dibayar, dan menu yang dihapus kasir dari tagihan tidak berubah di aplikasi.
- Menu sungguhan di Odoo 20: harga menu Odoo 12 ada di daftar harga per outlet (belum diekspor), dan saus masih tertanam di nama (232 kombinasi steak). Back office merancang ulang menjadi produk + pilihan + daftar harga per kasir. Paket (combo) dan foto menu belum didukung aplikasi.
- Pemberitahuan selisih penerimaan ke purchasing di luar aplikasi (aktivitas Odoo atau email). Di dalam aplikasi sudah tampil di beranda back office.
- Mode offline fase 2: membuka halaman staf tanpa sinyal (cache halaman/service worker), dengan memperhatikan sesi tablet bersama.
- Daftar barang per outlet untuk layar staf: setelah impor data induk, semua ±740 bahan tampil di setiap outlet (hitung boleh sebagian).
- Kelola staf dan PIN dari back office.
- Saran supplier per barang dari `product.supplierinfo` saat persetujuan minta barang; purchasing belum bisa mengubah jumlah di aplikasi (ubah di RFQ Odoo).
- Food cost di beranda back office (butuh BoM dan penjualan POS di Odoo 20, F3).
- Impor menu kasir, resep (BoM kit), perlengkapan, dan biaya/jasa ke Odoo 20 (F3). Impor bahan untuk produksi diulang dengan keputusan final back office di Excel.
- RLS PostgreSQL sebagai lapis kedua isolasi tenant.
- Logo Obonk versi vektor (aset sekarang hasil potong e-menu, cukup untuk layar HP). Tampilan halaman pelanggan Bebek H. Slamet dan Senyawa.
- Foto menu di halaman pelanggan (gambar produk Odoo belum disinkron).
