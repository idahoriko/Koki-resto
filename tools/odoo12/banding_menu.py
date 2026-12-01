"""Bandingkan draf menu Obonk Solo (e-menu 2025) dengan menu kasir Odoo 12 Solo, untuk ditinjau back office.

Pakai:
    php artisan odoo12:ekspor --data=outlet_pos,menu_kasir,kategori_pos,daftar_harga,pajak
    python3 tools/odoo12/banding_menu.py storage/app/private/odoo12/<waktu> database/data/menu-obonk-solo-2025.json

Keluaran: banding-menu-obonk-solo.xlsx di folder ekspor (diabaikan git; berisi data bisnis, jangan di-commit).
Isinya:
- Banding harga: tiap menu e-menu dicocokkan dengan menu di daftar harga kasir Solo Odoo 12 (pilihan seperti ukuran,
  rasa, atau saus dicoba sebagai nama terpisah, cara Odoo 12 menyimpannya);
- Hanya di kasir Odoo 12: menu yang dijual kasir tetapi tidak ada di e-menu;
- Pilihan di nama Odoo 12: saus dan cara penyajian yang dulu tertanam di nama produk kasir, dibanding pilihan draf;
- Keputusan back office: hal yang perlu dipastikan sebelum menu dipakai sungguhan.
Butuh Python 3 dan openpyxl.
"""
import csv
import json
import re
import sys
from collections import defaultdict

from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter

if len(sys.argv) != 3:
    sys.exit("Pakai: python3 tools/odoo12/banding_menu.py <folder ekspor> <menu json>")
D = sys.argv[1].rstrip("/")
MENU = json.load(open(sys.argv[2], encoding="utf-8"))
OUT = f"{D}/banding-menu-obonk-solo.xlsx"
R = lambda n: list(csv.DictReader(open(f"{D}/{n}.csv", encoding="utf-8")))

# Ejaan yang berbeda antara e-menu dan kasir Odoo 12.
SINONIM = {"BARBEQUE": "BBQ", "CAPPUCCINO": "CAPPUCINO", "NASI": "NASI PUTIH", "JERUK": "JERUK PERAS", "MILKSHAKE": "MILK SHAKE"}


def norm(name):
    return re.sub(r"[^A-Z0-9]", "", name.upper())


def ejaan(name):
    up = name.upper()
    out = {up}
    for a, b in SINONIM.items():
        out |= {re.sub(rf"\b{a}\b", b, x) for x in list(out)}
    return {norm(x) for x in out}


pos = next(r for r in R("outlet_pos") if r["name"] == "POS OBONK SOLO")
pricelist_id, pricelist_name = pos["pricelist_id"], pos["pricelist_id_nama"]
menu_kasir = R("menu_kasir")
nama_tmpl = {r["product_tmpl_id"]: r["name"] for r in menu_kasir}
harga = {}
for r in R("daftar_harga"):
    if r["pricelist_id"] == pricelist_id and r["applied_on"] == "1_product" and r["compute_price"] == "fixed":
        nama = r["product_tmpl_id_nama"] or nama_tmpl.get(r["product_tmpl_id"], "")
        harga[norm(nama)] = (nama, int(float(r["fixed_price"] or 0)))
pajak = R("pajak")

dipakai = set()


def cari(name):
    for k in ejaan(name):
        if k in harga:
            return k
    return None


def opsi(item):
    for o in item.get("options", []):
        spec = MENU["options"][o] if isinstance(o, str) else o
        yield spec["name"], [(v, 0) if isinstance(v, str) else (v[0], v[1]) for v in spec["values"]]


banding = []
for cat in MENU["categories"]:
    for item in cat["items"]:
        sized = any(n == "Ukuran" for n, _ in opsi(item))
        k = None if sized else (cari(item["name"]) or cari(f"{item['name']} REGULER"))
        if k:
            dipakai.add(k)
            banding.append([cat["brand"], cat["name"], item["name"], item["price"], harga[k][0], harga[k][1], ""])
            continue
        # Odoo 12 keeps a choice as its own product: SIRLOIN MELTIQUE SMALL, VANILLA MILK SHAKE, BBQ SAUCE.
        found = False
        for opt_name, values in opsi(item):
            if opt_name not in ("Ukuran", "Rasa", "Saus"):
                continue
            for value, extra in values:
                k = cari(f"{item['name']} {value}") or cari(f"{value} {item['name']}")
                if k:
                    found = True
                    dipakai.add(k)
                    banding.append([cat["brand"], cat["name"], f"{item['name']} · {value}", item["price"] + extra, harga[k][0], harga[k][1], ""])
            if found:
                break
        if not found:
            banding.append([cat["brand"], cat["name"], item["name"], item["price"], "", None,
                            "Tidak ada di daftar harga kasir Odoo 12 Solo"])

hanya_kasir = sorted((nama, h) for k, (nama, h) in harga.items() if k not in dipakai)

# Choices that used to be part of the product name (SIRLOIN WAGYU BBQ, TEH ES), Rp1 products no longer priced.
AKHIRAN = ["ALA BLACKPEPPER", "ALA OBONK", "ALA HOTEL", "BLACKPEPPER PROMO", "BLACKPEPPER", "MUSHROOM", "BBQ", "HANGAT", "HOT", "ICE", "ES"]
pilihan_lama = defaultdict(set)
for r in menu_kasir:
    nama = re.sub(r"\s+", " ", r["name"].upper()).strip()
    for a in AKHIRAN:
        if nama.endswith(f" {a}"):
            pilihan_lama[nama[: -len(a) - 1]].add(a)
            break
draf = {}
for cat in MENU["categories"]:
    for item in cat["items"]:
        for k in ejaan(item["name"]):
            draf.setdefault(k, (item["name"], "; ".join(f"{n}: {', '.join(v for v, _ in vals)}" for n, vals in opsi(item))))

keputusan = [
    ("Kematangan steak sapi", "Draf memberi pilihan Kematangan (Rare–Well Done) untuk steak sapi. Tidak tercetak di e-menu dan tidak ada di kasir Odoo 12. Tetap ditanyakan ke tamu, atau dihapus?"),
    ("Saus Salmon", "Draf: Barbeque atau Mushroom saja, mengikuti produk lama Odoo 12 (SALMON BBQ, SALMON MUSHROOM). E-menu hanya menulis \"pilihan saus spesial\"."),
    ("Rib Lokal", "E-menu: saus barbeque saja (draf tanpa pilihan). Odoo 12 dulu punya RIB LOKAL ALA OBONK, ALA HOTEL, ALA BLACKPEPPER."),
    ("Menu Senyawa", f"{sum(len(c['items']) for c in MENU['categories'] if c['brand'] == 'Senyawa')} menu Senyawa (pasta, dessert, salad, kudapan, mixed meat, minuman) ada di e-menu tetapi tidak ada di kasir Odoo 12 Solo. Dijual lewat kasir Obonk Solo yang sama, dan di perusahaan pajak yang sama?"),
    ("Harga tampil", "Harga e-menu = harga sebelum PB1 10% (sama dengan daftar harga kasir Odoo 12). Draf kasir Odoo 20 dan halaman tamu menampilkan harga sebelum pajak seperti e-menu; kasir Odoo 12 menampilkan harga termasuk pajak."),
    ("Tambahan kasir", "Menu di sheet \"Hanya di kasir Odoo 12\" (mis. es batu, air putih, dus, ice cream) tidak ada di draf QR. Perlu dipesan tamu lewat QR, atau cukup di kasir?"),
    ("Nama minuman", "Draf memakai nama e-menu dengan pilihan Es/Hangat (mis. \"Teh\"), bukan TEH ES / TEH HANGAT seperti Odoo 12. \"Hot Chocolate\" ditulis \"Chocolate\"; chocolate Senyawa ditulis \"Chocolate Senyawa\"."),
    ("Jumlah meja", "Data meja Odoo 12 tidak terbaca (akun baca-saja tanpa hak POS). Staging memakai meja 1–10; berapa meja Obonk Solo sebenarnya?"),
]

F = "Arial"
f_norm, f_bold, f_head, f_title = Font(name=F, size=10), Font(name=F, size=10, bold=True), Font(name=F, size=10, bold=True, color="FFFFFF"), Font(name=F, size=14, bold=True)
fill_head = PatternFill("solid", fgColor="1F1C1A")
fill_beda = PatternFill("solid", fgColor="FDE2E1")
fill_isi = PatternFill("solid", fgColor="FFF2CC")
wrap = Alignment(wrap_text=True, vertical="top")


def tabel(ws, header, rows, widths, start=1):
    for c, h in enumerate(header, 1):
        cell = ws.cell(row=start, column=c, value=h)
        cell.font, cell.fill = f_head, fill_head
    for r, row in enumerate(rows, start + 1):
        for c, v in enumerate(row, 1):
            cell = ws.cell(row=r, column=c, value=v)
            cell.font, cell.alignment = f_norm, wrap
    for c, w in enumerate(widths, 1):
        ws.column_dimensions[get_column_letter(c)].width = w
    ws.freeze_panes = ws.cell(row=start + 1, column=1)


wb = Workbook()
ws = wb.active
ws.title = "Ringkasan"
sama = sum(1 for b in banding if b[5] is not None and b[3] == b[5])
beda = sum(1 for b in banding if b[5] is not None and b[3] != b[5])
kosong = sum(1 for b in banding if b[5] is None)
ringkas = [
    ("Draf menu", f"{sum(len(c['items']) for c in MENU['categories'])} menu dalam {len(MENU['categories'])} kategori, dari {MENU['source']}"),
    ("Kasir Odoo 12", f"POS OBONK SOLO, daftar harga \"{pricelist_name}\" ({len(harga)} menu berharga)"),
    ("Pajak Odoo 12", "; ".join(f"{p['name']} {p['amount']}% ({'termasuk' if p['price_include'] == '1' else 'di luar'} harga)" for p in pajak)),
    ("Harga sama", f"{sama} baris banding"),
    ("Harga beda", f"{beda} baris banding (merah di sheet Banding harga)"),
    ("Tidak ada di kasir Odoo 12", f"{kosong} menu e-menu"),
    ("Hanya di kasir Odoo 12", f"{len(hanya_kasir)} menu"),
]
ws["A1"] = "Banding draf menu Obonk Solo dengan kasir Odoo 12"
ws["A1"].font = f_title
for i, (k, v) in enumerate(ringkas, 3):
    ws.cell(row=i, column=1, value=k).font = f_bold
    ws.cell(row=i, column=2, value=v).font = f_norm
ws.cell(row=len(ringkas) + 4, column=1, value="Harga dalam rupiah sebelum PB1. Kolom Selisih = harga draf − harga Odoo 12.").font = f_norm
ws.column_dimensions["A"].width = 28
ws.column_dimensions["B"].width = 110

ws = wb.create_sheet("Banding harga")
tabel(ws, ["Brand", "Kategori draf", "Menu draf", "Harga draf", "Menu kasir Odoo 12", "Harga Odoo 12", "Selisih", "Catatan"],
      [b[:6] + [None, b[6]] for b in banding], [10, 22, 34, 12, 38, 13, 11, 44])
for r in range(2, len(banding) + 2):
    ws[f"G{r}"] = f'=IF(F{r}="","",D{r}-F{r})'
    ws[f"G{r}"].font = f_norm
    for col in "DFG":
        ws[f"{col}{r}"].number_format = '#,##0;-#,##0;"-"'
    b = banding[r - 2]
    if b[5] is not None and b[3] != b[5]:
        for c in range(1, 9):
            ws.cell(row=r, column=c).fill = fill_beda

ws = wb.create_sheet("Hanya di kasir Odoo 12")
tabel(ws, ["Menu kasir Odoo 12", "Harga Odoo 12"], [[n, h] for n, h in hanya_kasir], [40, 14])
for r in range(2, len(hanya_kasir) + 2):
    ws[f"B{r}"].number_format = "#,##0"

ws = wb.create_sheet("Pilihan di nama Odoo 12")
rows = []
for base, akhiran in sorted(pilihan_lama.items()):
    d = draf.get(norm(base)) or draf.get(norm(base.replace(" REGULER", "").replace(" SMALL", "")))
    rows.append([base, ", ".join(sorted(akhiran)), d[0] if d else "", d[1] if d else ""])
tabel(ws, ["Menu Odoo 12 (tanpa akhiran)", "Akhiran di nama produk Odoo 12", "Menu draf", "Pilihan di draf"], rows, [36, 34, 26, 60])

ws = wb.create_sheet("Keputusan back office")
tabel(ws, ["Hal", "Yang perlu diputuskan", "Keputusan back office"], [[k, v, ""] for k, v in keputusan], [22, 100, 40])
for r in range(2, len(keputusan) + 2):
    ws[f"C{r}"].fill = fill_isi

wb.save(OUT)
print(f"{OUT}: {sama} sama, {beda} beda, {kosong} tidak ada di Odoo 12, {len(hanya_kasir)} hanya di kasir Odoo 12")
