"""Buat rencana impor data induk Odoo 12 -> Odoo 20 dari Excel rekomendasi dan CSV ekspor.

Pakai:
    python3 tools/odoo12/rencana_impor.py storage/app/private/odoo12/<waktu>
    php artisan odoo:impor-data-induk storage/app/private/odoo12/<waktu>              # uji kering
    php artisan odoo:impor-data-induk storage/app/private/odoo12/<waktu> --jalankan  # tulis ke Odoo 20

Masukan: folder hasil `php artisan odoo12:ekspor` beserta rekomendasi-pembersihan-data-odoo12.xlsx
(dari buat_rekomendasi.py, boleh sudah diisi back office). Keluaran: <folder>/impor-odoo20/ berisi
satuan, kategori, produk, hpp, supplier, harga_supplier (CSV) dan laporan.md. Folder itu berisi data
bisnis dan diabaikan git.

Tahap ini hanya bahan distok, biaya per outlet, supplier, dan harga supplier. Menu kasir, resep (BoM),
perlengkapan, dan biaya/jasa menyusul di F3. Stok awal tidak diimpor: diambil dari hitung stok pertama
lewat aplikasi.

Keputusan back office di Excel:
- kosong atau "Setuju": ikuti kolom Rekomendasi;
- "Jangan impor": dilewati;
- "Ubah (tulis di catatan)": pakai kolom usulan (satuan, isi) yang sudah diedit di Excel. Baris yang
  rekomendasinya bukan Impor tidak diimpor otomatis dan tercatat di laporan untuk ditangani.
Biaya: HPP per outlet di tab Produk, diganti "HPP yang benar" di tab HPP kosong bila diisi.
Biaya dan harga di sini masih per satuan Odoo 12; perintah impor yang mengonversinya ke satuan baru.
"""
import collections as C
import csv
import os
import re
import sys

from openpyxl import load_workbook

from aturan import OUTLETS, SHORT, kunci_supplier, usul_kategori

if len(sys.argv) != 2:
    sys.exit("Pakai: python3 tools/odoo12/rencana_impor.py <folder hasil odoo12:ekspor>")
D = sys.argv[1].rstrip("/")
XLSX = f"{D}/rekomendasi-pembersihan-data-odoo12.xlsx"
OUT = f"{D}/impor-odoo20"
if not os.path.exists(XLSX):
    sys.exit(f"Excel rekomendasi tidak ada: {XLSX}. Jalankan dulu tools/odoo12/buat_rekomendasi.py {D}")
R = lambda n: list(csv.DictReader(open(f"{D}/{n}.csv", encoding="utf-8")))

wb = load_workbook(XLSX, read_only=True, data_only=True)


def sheet(name):
    rows = list(wb[name].iter_rows(values_only=True))
    head = [str(h) if h is not None else "" for h in rows[0]]
    return [dict(zip(head, r)) for r in rows[1:] if any(v is not None for v in r)]


def teks(v):
    return "" if v is None else str(v).strip()


def angka(v):
    try:
        return float(str(v).replace(",", "."))
    except (TypeError, ValueError):
        return 0.0


def kunci(nama):
    return re.sub(r"[^a-z0-9]+", "-", nama.lower()).strip("-")


UBAH = "Ubah (tulis di catatan)"
SATUAN = {"kg": "kg", "l": "L", "pcs": "pcs", "unit(s)": "pcs", "unit": "pcs", "porsi": "porsi", "ekor": "ekor"}
SATUAN_BARU = ["pcs", "porsi", "ekor"]  # Odoo 20 sudah punya kg, g, L, ml
REV = {v: k for k, v in SHORT.items()}

lapor = C.defaultdict(list)

# ---------- kategori ----------
kat_usul = {}
for k in sheet("Kategori"):
    if teks(k["Kategori Odoo 12"]):
        kat_usul[teks(k["Kategori Odoo 12"])] = teks(k["Usulan kategori Odoo 20"]) or usul_kategori(teks(k["Kategori Odoo 12"]))

# ---------- bahan ----------
hpp_benar = {(int(h["ID Odoo 12"]), teks(h["Outlet"])): angka(h["HPP yang benar (Rp)"])
             for h in sheet("HPP kosong") if angka(h["HPP yang benar (Rp)"]) > 0}
produk_csv = {r["id"]: r for r in R("produk")}

produk, hpp, kategori = [], [], {}
for p in sheet("Produk"):
    pid = int(p["ID Odoo 12"])
    rek, kep = teks(p["Rekomendasi"]), teks(p["Keputusan back office"])
    if teks(p["Kelompok usulan"]) != "Bahan distok":
        if rek in ("Impor", "Periksa") and kep != "Jangan impor":
            lapor["F3: " + teks(p["Kelompok usulan"])].append(pid)
        continue
    if kep == "Jangan impor":
        lapor["Dilewati: keputusan back office"].append(pid)
        continue
    if rek != "Impor":
        if kep == UBAH:
            lapor["Perlu ditangani: diubah back office tetapi rekomendasinya bukan Impor"].append(f"{pid} {teks(p['Nama produk'])}")
        continue

    usul = teks(p["Usulan satuan stok"])
    dasar = re.sub(r"\s*\(.*\)$", "", usul).lower()
    satuan = SATUAN.get(dasar)
    if not satuan:
        satuan = "pcs"
        lapor[f"Satuan {usul or '-'} diganti pcs"].append(f"{pid} {teks(p['Nama produk'])}")
    isi = angka(p["Isi per kemasan beli"]) or 1.0
    if teks(p["Keyakinan satuan"]) == "Perlu cek":
        lapor["Satuan perlu dicek (nama tidak menyebut ukuran)"].append(f"{pid} {teks(p['Nama produk'])}")

    kat = kat_usul.get(teks(p["Kategori Odoo 12"])) or usul_kategori(teks(p["Kategori Odoo 12"]))
    kategori[kunci(kat)] = kat
    produk.append([pid, teks(p["Nama produk"]), kunci(kat), satuan, f"{isi:g}", teks(p["Keyakinan satuan"])])

    ada_biaya = False
    for o in OUTLETS:
        biaya = hpp_benar.get((pid, SHORT[o])) or angka(p.get(f"HPP {SHORT[o]} (Rp)"))
        if biaya > 0:
            hpp.append([pid, o, f"{biaya:g}"])
            ada_biaya = True
    induk = angka(produk_csv.get(str(pid), {}).get("standard_price"))
    if induk > 0:
        hpp.append([pid, "PT KOKI", f"{induk:g}"])
        ada_biaya = True
    if not ada_biaya:
        lapor["Bahan tanpa HPP di outlet mana pun (biaya Rp 0)"].append(f"{pid} {teks(p['Nama produk'])}")

ids_produk = {r[0] for r in produk}

# ---------- supplier ----------
supplier, partner_ke_kunci, dipakai_kunci = [], {}, set()
for s in sheet("Supplier"):
    rek, kep = teks(s["Rekomendasi"]), teks(s["Keputusan back office"])
    nama = teks(s["Nama supplier"])
    if kep == "Jangan impor":
        continue
    if rek == "Jangan impor" and kep != UBAH:
        # Excel dari aturan lama menandai kontak bersama (tanpa perusahaan) sebagai "hanya Batam"; yang benar-benar
        # Batam punya perusahaan OBONK BATAM.
        if teks(s["Perusahaan Odoo 12"]):
            continue
        lapor["Supplier bersama Odoo 12 yang di Excel lama tertulis 'Jangan impor' (aturan lama salah), tetap diimpor"].append(nama)
    ids = [i.strip() for i in teks(s["ID Odoo 12"]).split(",") if i.strip()]
    k = kunci_supplier(nama).lower() or f"id{ids[0]}"
    if k in dipakai_kunci:
        k = f"{k}-{ids[0]}"
    dipakai_kunci.add(k)
    perusahaan = [c.strip() for c in teks(s["Perusahaan Odoo 12"]).split(",") if c.strip() and "BATAM" not in c]
    # Satu outlet saja: tetap milik perusahaan outlet itu (seperti Odoo 12). Gabungan dan PT KOKI: dipakai bersama.
    milik = perusahaan[0] if len(perusahaan) == 1 and perusahaan[0] in OUTLETS else ""
    supplier.append([k, nama, teks(s["Telepon"]), teks(s["Kota"]), milik, ";".join(ids)])
    for i in ids:
        partner_ke_kunci[i] = k

# ---------- harga supplier ----------
tmpl_ke_produk = {r["product_tmpl_id"]: int(r["id"]) for r in produk_csv.values()}
bersama = {r["id"]: r for r in R("harga_supplier")}
solo = {r["id"]: r for r in R("harga_supplier_obonk_solo")}
harga = []
for hid, h in {**solo, **bersama}.items():
    pid = tmpl_ke_produk.get(h["product_tmpl_id"])
    if pid not in ids_produk:
        lapor["Harga supplier dilewati: bahan tidak diimpor"].append(hid)
        continue
    if h["name"] not in partner_ke_kunci:
        lapor["Harga supplier dilewati: supplier tidak diimpor"].append(hid)
        continue
    harga.append([hid, partner_ke_kunci[h["name"]], pid, "" if hid in bersama else "OBONK SOLO",
                  h["price"], h["min_qty"] or "0", h["delay"] or "0"])

# ---------- tulis ----------
os.makedirs(OUT, exist_ok=True)


def tulis(nama, head, rows):
    with open(f"{OUT}/{nama}.csv", "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(head)
        w.writerows(rows)


tulis("satuan", ["name"], [[s] for s in SATUAN_BARU])
tulis("kategori", ["key", "name", "parent_key"], [["bahan", "Bahan", ""]] + [[k, v, "bahan"] for k, v in sorted(kategori.items())])
tulis("produk", ["odoo12_id", "name", "category_key", "uom", "factor", "confidence"], sorted(produk))
tulis("hpp", ["odoo12_id", "company", "cost"], sorted(hpp))
tulis("supplier", ["key", "name", "phone", "city", "company", "odoo12_ids"], sorted(supplier))
tulis("harga_supplier", ["odoo12_id", "supplier_key", "product_odoo12_id", "company", "price", "min_qty", "delay"],
      sorted(harga, key=lambda r: int(r[0])))

per_satuan = C.Counter(r[3] for r in produk)
ringkas = [
    ("Satuan baru", len(SATUAN_BARU)),
    ("Kategori (termasuk induk Bahan)", len(kategori) + 1),
    ("Bahan distok", len(produk)),
    ("Biaya per perusahaan (di atas Rp 0)", len(hpp)),
    ("Supplier", len(supplier)),
    ("  dipakai bersama", sum(1 for s in supplier if not s[4])),
    ("  milik satu outlet", sum(1 for s in supplier if s[4])),
    ("Harga supplier", len(harga)),
]
with open(f"{OUT}/laporan.md", "w", encoding="utf-8") as f:
    f.write(f"# Rencana impor data induk ke Odoo 20\n\nSumber: {os.path.basename(D)} dan Excel rekomendasi"
            f" ({sum(1 for p in sheet('Produk') if teks(p['Keputusan back office']))} keputusan back office terisi).\n\n")
    f.write("| Data | Jumlah |\n|---|---|\n" + "".join(f"| {a} | {b} |\n" for a, b in ringkas))
    f.write("\nSatuan bahan: " + ", ".join(f"{k} {v}" for k, v in per_satuan.most_common()) + "\n")
    f.write("\nBiaya dan harga di file ini masih per satuan Odoo 12; `odoo:impor-data-induk` membaginya dengan kolom factor"
            " (isi satuan baru per satuan Odoo 12).\n")
    for judul, isi in lapor.items():
        f.write(f"\n## {judul} ({len(isi)})\n\n")
        f.write("".join(f"- {x}\n" for x in isi[:40]))
        if len(isi) > 40:
            f.write(f"- … dan {len(isi) - 40} lagi\n")

for a, b in ringkas:
    print(f"{a}: {b}")
for judul, isi in lapor.items():
    print(f"{judul}: {len(isi)}")
print(f"Laporan: {OUT}/laporan.md")
