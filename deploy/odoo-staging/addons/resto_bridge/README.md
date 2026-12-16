# resto_bridge

Modul kecil PT Koki di atas Odoo 20 standar. Saat ini isinya hanya tampilan layar kasir POS Obonk. Alur kasir,
pembayaran, pajak, dan jurnal tidak diubah.

## Tampilan kasir Obonk

Berlaku hanya di kasir Obonk: perusahaan **OBONK ...** (kasir Solo sejak 9 Des 2026, dan outlet Obonk di produksi)
atau **POS OBONK ...** (pola Odoo 12). Kelas `koki-obonk` di `<body>` dipasang `obonk_theme.js` setelah data kasir dimuat. Kasir Bebek H. Slamet tetap tampilan bawaan Odoo.

- Header merah Obonk `#B83230` dengan garis emas `#E4B77B` dan logo Obonk putih; latar krem `#F5F1EA`.
- Tombol utama (Payment, Validate) merah; tab aktif di header emas.
- Huruf League Spartan dari fonts.bunny.net (seperti halaman tamu); tanpa internet kembali ke sans-serif.
- Tombol kategori, kartu menu, tombol bayar, dan numpad lebih besar untuk tablet.

Warna dan ukuran ada di `static/src/pos/obonk_theme.scss`.

## Pasang, perbarui, lepas

```bash
deploy/odoo-staging/pasang-resto-bridge.sh root@<vps>
```

Skrip menyalin modul ke `/mnt/extra-addons` di container `koki-odoo` (volume Docker yang sudah ada, jadi compose di
hPanel tidak diubah), memasang atau memperbarui modul, lalu memulai ulang Odoo. Kasir memuat ulang layar untuk
memakainya. Bila container dibuat ulang dengan volume baru, jalankan skrip ini lagi.

Untuk melepas: Apps → KOKI Resto Bridge → Uninstall, lalu muat ulang layar kasir.

Terpasang di staging 8 Des 2026.
