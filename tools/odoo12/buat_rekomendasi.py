"""Bangun file Excel rekomendasi pembersihan data Odoo 12 -> Odoo 20 untuk back office PT Koki.

Pakai:
    php artisan odoo12:ekspor
    python3 tools/odoo12/buat_rekomendasi.py storage/app/private/odoo12/<waktu>

Masukan: folder hasil `php artisan odoo12:ekspor` (CSV). Keluaran: rekomendasi-pembersihan-data-odoo12.xlsx
di folder yang sama. Folder itu diabaikan git karena berisi data bisnis; jangan pindahkan file hasil ke repo.
Butuh Python 3 dan openpyxl (`python3 -m pip install --user openpyxl`).

Aturan rekomendasi ada di fungsi kelompok(), usulan_satuan(), dan blok "Rekomendasi" di bawah. Semuanya usulan
otomatis yang ditinjau back office; keputusan akhir ada di kolom kuning file Excel.
"""
import csv, re, sys, collections as C
from openpyxl import Workbook
from openpyxl.styles import Font, PatternFill, Alignment, Border, Side
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.datavalidation import DataValidation

if len(sys.argv) != 2:
    sys.exit("Pakai: python3 tools/odoo12/buat_rekomendasi.py <folder hasil odoo12:ekspor>")
D = sys.argv[1].rstrip("/")
OUT = f"{D}/rekomendasi-pembersihan-data-odoo12.xlsx"
R = lambda n: list(csv.DictReader(open(f"{D}/{n}.csv", encoding="utf-8")))

OBONK = ["OBONK SOLO", "OBONK BALI", "OBONK BUARAN", "OBONK JATIWARINGIN"]
BEBEK = ["BEBEK H.SLAMET JATIWARINGIN", "BEBEK H.SLAMET BUARAN", "BEBEK H.SLAMET KARTINI"]
OUTLETS = OBONK + BEBEK
SHORT = {"OBONK SOLO": "Obonk Solo", "OBONK BALI": "Obonk Bali", "OBONK BUARAN": "Obonk Buaran",
         "OBONK JATIWARINGIN": "Obonk Jatiwaringin", "BEBEK H.SLAMET JATIWARINGIN": "Bebek Jatiwaringin",
         "BEBEK H.SLAMET BUARAN": "Bebek Buaran", "BEBEK H.SLAMET KARTINI": "Bebek Kartini"}

produk_all = R("produk")
produk = [r for r in produk_all if r["active"] == "1"]
hpp = {r["id"]: r for r in R("hpp_per_perusahaan")}
stok = R("stok")
stok_sum = C.defaultdict(float)
for s in stok:
    stok_sum[(s["product_id"], s["company_id_nama"])] += float(s["quantity"] or 0)

BIAYA = {"TRANSPORTASI", "GAJI", "LISTRIK", "PDAM", "WIFI", "TELEPON", "ADMINISTRASI BANK", "MANAJEMEN FEE",
         "BONUS KARYAWAN", "THR KARYAWAN", "PENGEMBANGAN KARYAWAN", "PERJALANAN DINAS",
         "RENOVASI, PERBAIKAN, DAN PEMELIHARAAN", "PEMELIHARAAN", "KEAMANAN", "SOSIAL", "MARKETING",
         "FASILITAS KARYAWAN", "DANA TAKTIS DAN MAKAN KARYAWAN", "PULSA", "PENGIRIMAN BAHAN BAKU",
         "PENGIRIMAN PAKET", "ATK DAPUR PUSAT", "OTHERS", "LAIN-LAIN", "ASURANSI", "OTHER INCOME"}
BAHAN_KATA = ["GROCERIES", "PERISHABLE", "SEASONING", "FROZEN", "BEEF", "CHICKEN", "FISH", "SALMON", "DAGING",
              "FRUIT", "BEBEK", "MIXED MEAT", "MENU STORABLE"]
DAGING_KATA = ["BEEF", "CHICKEN", "FISH", "SALMON", "DAGING", "MIXED MEAT", "BEBEK"]


def kelompok(cat, typ, pos):
    if cat.startswith("PAJAK") or cat in BIAYA:
        return "Biaya / jasa"
    if cat.startswith("MENU STORABLE"):
        return "Bahan distok"
    if cat.startswith("MENU") or cat in {"PROMO", "EVENT SAMARA"} or (pos and typ != "product"):
        return "Menu dijual"
    if cat.startswith(("PERLENGKAPAN", "KEBERSIHAN", "PERALATAN")):
        return "Perlengkapan"
    if any(k in cat for k in BAHAN_KATA):
        return "Bahan distok"
    if typ == "service":
        return "Biaya / jasa"
    return "Lain-lain"


def brand_menu(cat):
    if "BEBEK" in cat:
        return "Bebek H. Slamet"
    if any(k in cat for k in ["STEAK", "PASTA", "SHAKE", "MIXED MEAT", "DESSERT", "DESERT", "SALAD", "SOUP"]):
        return "Obonk"
    return "Periksa"


UKURAN = re.compile(r"(\d+(?:[.,]\d+)?)\s*(KG|GRAM|GR|G|ML|LITER|LTR|LT|L)\b", re.I)
KG_SAJA = re.compile(r"\bKG\b", re.I)
KEMASAN = re.compile(r"\b(PACK|BOTOL|BTL|GERIGEN|JERIGEN|KALENG|DUS|SACHET|BKS|BUNGKUS|PAIL|BALL|KARUNG|ZAK|POUCH|BAG)\b", re.I)


def usulan_satuan(nama, cat, uom12):
    m = UKURAN.search(nama)
    daging = any(k in cat for k in DAGING_KATA)
    if m:
        val = float(m.group(1).replace(",", "."))
        u = m.group(2).upper()
        if u in ("GR", "GRAM", "G"):
            if daging and val <= 1000 and not KEMASAN.search(nama):
                return f"pcs (porsi {m.group(1)} gr)", "", "Tinggi", "Daging porsi siap masak: tetap dihitung per potong."
            return "kg", round(val / 1000, 4), "Tinggi" if KEMASAN.search(nama) else "Sedang", f"Isi {m.group(1)} gr per kemasan."
        if u == "KG":
            return "kg", val, "Tinggi" if KEMASAN.search(nama) else "Sedang", f"Isi {m.group(1)} kg per kemasan."
        if u == "ML":
            return "L", round(val / 1000, 4), "Tinggi" if KEMASAN.search(nama) else "Sedang", f"Isi {m.group(1)} ml per kemasan."
        return "L", val, "Tinggi" if KEMASAN.search(nama) else "Sedang", f"Isi {m.group(1)} liter per kemasan."
    if KG_SAJA.search(nama):
        return "kg", 1, "Tinggi", "Nama memakai 'KG': 1 PCS di Odoo 12 = 1 kg."
    if re.search(r"\bEKOR\b", nama, re.I):
        return "ekor", "", "Sedang", ""
    if re.search(r"\bPORSI\b", nama, re.I):
        return "porsi", "", "Sedang", ""
    return (uom12 or "pcs").lower(), "", "Perlu cek", "Nama tidak menyebut ukuran."


def norm_nama(n):
    n = re.sub(r"\s*\([^)]*\)\s*$", "", n.upper())
    return re.sub(r"[^A-Z0-9]", "", n)


grup = C.defaultdict(list)
for r in produk:
    grup[norm_nama(r["name"])].append(r["id"])

baris = []
for r in produk:
    cat = r["categ_id_nama"] or "-"
    typ = r["type"]
    pos = r["available_in_pos"] == "1"
    k = kelompok(cat, typ, pos)
    h = hpp.get(r["id"], {})
    hpp_outlet = [float(h.get(o) or 0) for o in OUTLETS]
    pakai_obonk = any(hpp_outlet[i] > 0 or stok_sum[(r["id"], o)] > 0 for i, o in enumerate(OBONK))
    pakai_bebek = any(hpp_outlet[4 + i] > 0 or stok_sum[(r["id"], o)] > 0 for i, o in enumerate(BEBEK))
    dipakai = pakai_obonk or pakai_bebek
    if k == "Menu dijual":
        brand = brand_menu(cat)
    else:
        brand = "Keduanya" if pakai_obonk and pakai_bebek else "Obonk" if pakai_obonk else "Bebek H. Slamet" if pakai_bebek else "Belum dipakai"

    satuan, isi, yakin, cat_satuan = ("", "", "", "")
    if k == "Bahan distok":
        satuan, isi, yakin, cat_satuan = usulan_satuan(r["name"], cat, r["uom_id_nama"])
        if dipakai:
            rek, alasan = "Impor", "Bahan dipakai outlet (ada HPP atau stok)."
        else:
            rek, alasan = "Arsipkan", "Tidak ada HPP maupun stok di outlet mana pun."
    elif k == "Menu dijual":
        if cat == "EVENT SAMARA":
            rek, alasan = "Periksa", "Menu event: masih dijual?"
        else:
            rek, alasan = "Impor", "Menu kasir. Butuh resep (BoM kit) di Odoo 20 agar penjualan mengurangi bahan."
    elif k == "Perlengkapan":
        if typ == "product" and dipakai:
            rek, alasan = "Periksa", "Perlengkapan yang distok di Odoo 12: perlu tetap dihitung stoknya?"
        elif typ == "product":
            rek, alasan = "Arsipkan", "Perlengkapan distok tanpa HPP maupun stok di outlet mana pun."
        else:
            rek, alasan = "Impor", "Barang habis pakai, tidak dihitung stoknya."
    elif k == "Biaya / jasa":
        rek, alasan = "Periksa", "Biaya/jasa: impor sebagai produk jasa untuk tagihan, atau cukup akun biaya (keputusan finance)."
    else:
        rek, alasan = ("Arsipkan", "Produk uji coba.") if cat == "TEST FOOD" else ("Periksa", "Kategori tidak jelas.")

    ganda = [i for i in grup[norm_nama(r["name"])] if i != r["id"]]
    if ganda and rek == "Impor":
        alasan += " Ada nama serupa (varian wilayah?): pertimbangkan digabung; di Odoo 20 HPP dan supplier bisa beda per perusahaan."
    if cat_satuan:
        alasan += f" Satuan: {cat_satuan}"
    baris.append([int(r["id"]), r["name"], cat, typ, r["uom_id_nama"], "Ya" if pos else "", k, brand, rek, alasan.strip(),
                  satuan, isi, yakin, *hpp_outlet, None, ", ".join(ganda[:5]), "", ""])

urut_k = {"Bahan distok": 0, "Menu dijual": 1, "Perlengkapan": 2, "Biaya / jasa": 3, "Lain-lain": 4}
baris.sort(key=lambda b: (urut_k[b[6]], b[2], b[1]))

# ---------- styles ----------
F = "Arial"
f_norm = Font(name=F, size=10)
f_bold = Font(name=F, size=10, bold=True)
f_head = Font(name=F, size=10, bold=True, color="FFFFFF")
f_title = Font(name=F, size=14, bold=True)
f_link = Font(name=F, size=10, color="008000")
fill_head = PatternFill("solid", fgColor="1F1C1A")
fill_isi = PatternFill("solid", fgColor="FFF2CC")
fill_input_head = PatternFill("solid", fgColor="E04E1B")
thin = Side(style="thin", color="D9D9D9")
border = Border(bottom=thin)
wrap = Alignment(wrap_text=True, vertical="top")
top = Alignment(vertical="top")

wb = Workbook()


def tabel(ws, headers, rows, widths, isi_cols=(), number_cols=None, start_row=1):
    number_cols = number_cols or {}
    for c, h in enumerate(headers, 1):
        cell = ws.cell(row=start_row, column=c, value=h)
        cell.font = f_head
        cell.fill = fill_input_head if c in isi_cols else fill_head
        cell.alignment = Alignment(wrap_text=True, vertical="center")
    for r_i, row in enumerate(rows, start_row + 1):
        for c, v in enumerate(row, 1):
            cell = ws.cell(row=r_i, column=c, value=v)
            cell.font = f_norm
            cell.alignment = top
            cell.border = border
            if c in isi_cols:
                cell.fill = fill_isi
            if c in number_cols:
                cell.number_format = number_cols[c]
    for c, w in enumerate(widths, 1):
        ws.column_dimensions[get_column_letter(c)].width = w
    ws.freeze_panes = ws.cell(row=start_row + 1, column=3)
    ws.auto_filter.ref = f"A{start_row}:{get_column_letter(len(headers))}{start_row + len(rows)}"
    ws.row_dimensions[start_row].height = 32


def pilihan(ws, col, first, last, opsi):
    dv = DataValidation(type="list", formula1='"' + ",".join(opsi) + '"', allow_blank=True)
    dv.error = "Pilih dari daftar."
    ws.add_data_validation(dv)
    dv.add(f"{col}{first}:{col}{last}")


# ---------- Stok (raw, dipakai rumus) ----------
ws_stok = wb.active
ws_stok.title = "Stok"
stok_rows = [[int(s["product_id"]), s["product_id_nama"], s["company_id_nama"], s["location_id_nama"], float(s["quantity"] or 0)]
             for s in stok if s["company_id_nama"] in OUTLETS]
tabel(ws_stok, ["ID produk", "Produk", "Perusahaan", "Lokasi", "Jumlah"], stok_rows, [10, 50, 30, 18, 12],
      number_cols={5: "#,##0.###;-#,##0.###;-"})
ws_stok.freeze_panes = "A2"

# ---------- Produk ----------
ws = wb.create_sheet("Produk", 0)
H_PROD = ["ID Odoo 12", "Nama produk", "Kategori Odoo 12", "Tipe Odoo 12", "Satuan Odoo 12", "Menu kasir",
          "Kelompok usulan", "Brand", "Rekomendasi", "Alasan", "Usulan satuan stok", "Isi per kemasan beli",
          "Keyakinan satuan"] + [f"HPP {SHORT[o]} (Rp)" for o in OUTLETS] + \
         ["Stok semua outlet", "Nama serupa (ID)", "Keputusan back office", "Catatan back office"]
n = len(baris)
c_stok = 14 + len(OUTLETS)          # column number of "Stok semua outlet"
c_kep = c_stok + 2
num = {c: '#,##0;-#,##0;-' for c in range(14, 14 + len(OUTLETS))}
num[c_stok] = "#,##0.###;-#,##0.###;-"
num[12] = "0.####"
tabel(ws, H_PROD, baris, [10, 44, 26, 10, 10, 8, 15, 15, 12, 60, 18, 11, 11] + [12] * len(OUTLETS) + [12, 18, 18, 30],
      isi_cols=(c_kep, c_kep + 1), number_cols=num)
L_stok = get_column_letter(c_stok)
last_stok = len(stok_rows) + 1
for i in range(2, n + 2):
    ws[f"{L_stok}{i}"] = f"=SUMIFS(Stok!$E$2:$E${last_stok},Stok!$A$2:$A${last_stok},A{i})"
    ws[f"{L_stok}{i}"].font = f_link
    ws[f"J{i}"].alignment = wrap
pilihan(ws, get_column_letter(c_kep), 2, n + 1, ["Setuju", "Ubah (tulis di catatan)", "Jangan impor"])

# ---------- HPP kosong ----------
ws_h = wb.create_sheet("HPP kosong", 1)
h_rows = []
for b in baris:
    pid = str(b[0])
    for i, o in enumerate(OUTLETS):
        q = stok_sum[(pid, o)]
        if q > 0 and b[13 + i] == 0:
            lain = [v for v in b[13:13 + len(OUTLETS)] if v > 0]
            h_rows.append([b[0], b[1], SHORT[o], None, min(lain) if lain else None, max(lain) if lain else None, None, ""])
tabel(ws_h, ["ID Odoo 12", "Nama produk", "Outlet", "Stok di outlet ini", "HPP terendah outlet lain (Rp)",
             "HPP tertinggi outlet lain (Rp)", "HPP yang benar (Rp)", "Catatan"],
      h_rows, [10, 44, 20, 12, 16, 16, 16, 30], isi_cols=(7, 8),
      number_cols={4: "#,##0.###;-#,##0.###;-", 5: "#,##0;-#,##0;-", 6: "#,##0;-#,##0;-", 7: "#,##0;-#,##0;-"})
REV = {v: k for k, v in SHORT.items()}
for i, row in enumerate(h_rows, 2):
    ws_h[f"D{i}"] = f'=SUMIFS(Stok!$E$2:$E${last_stok},Stok!$A$2:$A${last_stok},A{i},Stok!$C$2:$C${last_stok},"{REV[row[2]]}")'
    ws_h[f"D{i}"].font = f_link

# ---------- Kategori ----------
ws_k = wb.create_sheet("Kategori", 2)
kat = sorted({b[2] for b in baris})
k_rows = []
for c in kat:
    k_first = next(b[6] for b in baris if b[2] == c)
    usul = re.sub(r"\s+(MANUAL|NEW)$", "", c)
    cat_note = "Gabung ke kategori dasar (akhiran MANUAL/NEW)." if usul != c else ""
    if k_first == "Biaya / jasa":
        cat_note = "Kategori biaya: cukup akun biaya atau produk jasa (keputusan finance)."
    k_rows.append([c, None, k_first, usul.title(), cat_note, "", ""])
tabel(ws_k, ["Kategori Odoo 12", "Jumlah produk aktif", "Kelompok usulan", "Usulan kategori Odoo 20", "Alasan",
             "Keputusan back office", "Catatan"], k_rows, [40, 12, 16, 34, 52, 18, 30], isi_cols=(6, 7))
for i in range(2, len(k_rows) + 2):
    ws_k[f"B{i}"] = f"=COUNTIF(Produk!$C$2:$C${n + 1},A{i})"
    ws_k[f"B{i}"].font = f_link
pilihan(ws_k, "F", 2, len(k_rows) + 1, ["Setuju", "Ubah (tulis di catatan)", "Jangan impor"])
ws_k.freeze_panes = "B2"

# ---------- Satuan ----------
ws_s = wb.create_sheet("Satuan", 3)
s_rows = []
for u in R("satuan"):
    if u["active"] != "1":
        continue
    cat_u = u["category_id_nama"]
    usul = {"Weight": "kg / g", "Volume": "L / ml", "Porsi": "porsi"}.get(cat_u, "pcs" if u["name"].upper() in ("PCS", "UNIT(S)", "UNIT") else u["name"].lower())
    s_rows.append([u["name"], cat_u, None, usul, "", ""])
tabel(ws_s, ["Satuan Odoo 12", "Kategori satuan", "Dipakai produk aktif", "Usulan Odoo 20", "Keputusan back office", "Catatan"],
      s_rows, [22, 20, 14, 18, 18, 30], isi_cols=(5, 6))
for i in range(2, len(s_rows) + 2):
    ws_s[f"C{i}"] = f"=COUNTIF(Produk!$E$2:$E${n + 1},A{i})"
    ws_s[f"C{i}"].font = f_link
ws_s.freeze_panes = "B2"

# ---------- Supplier ----------
ws_p = wb.create_sheet("Supplier", 4)
harga_solo = {r["name"] for r in R("harga_supplier_obonk_solo")}
sg = C.defaultdict(list)
for s in R("supplier"):
    key = re.sub(r"[^A-Z0-9]", "", re.sub(r"^(PT|CV|TOKO|UD)\.?\s+", "", s["name"].upper().strip()))
    sg[key].append(s)
p_rows = []
for key, rows in sg.items():
    names = C.Counter(r["name"].strip() for r in rows)
    cos = sorted({r["company_id_nama"] for r in rows if r["company_id_nama"]})
    aktif_cos = [c for c in cos if "BATAM" not in c]
    ids = [r["id"] for r in rows]
    phone = next((r["phone"] or r["mobile"] for r in rows if r["phone"] or r["mobile"]), "")
    city = next((r["city"] for r in rows if r["city"]), "")
    punya_harga = any(i in harga_solo for i in ids)
    if not aktif_cos:
        rek, al = "Jangan impor", "Hanya dipakai Obonk Batam (sudah tutup)."
    elif len(rows) > 1:
        rek, al = "Gabung", f"Tercatat {len(rows)} kali di {len(cos)} perusahaan: jadikan satu kontak bersama."
    else:
        rek, al = "Impor", ""
    p_rows.append([names.most_common(1)[0][0], len(cos), ", ".join(cos), ", ".join(ids), phone, city,
                   "Ya" if punya_harga else "", rek, al, "", ""])
p_rows.sort(key=lambda r: ({"Gabung": 0, "Impor": 1, "Jangan impor": 2}[r[7]], r[0].upper()))
tabel(ws_p, ["Nama supplier", "Jumlah perusahaan", "Perusahaan Odoo 12", "ID Odoo 12", "Telepon", "Kota",
             "Punya harga beli (Solo)", "Rekomendasi", "Alasan", "Keputusan back office", "Catatan"],
      p_rows, [36, 11, 50, 22, 16, 16, 11, 13, 46, 18, 30], isi_cols=(10, 11))
pilihan(ws_p, "J", 2, len(p_rows) + 1, ["Setuju", "Ubah (tulis di catatan)", "Jangan impor"])

# ---------- Perusahaan & kasir ----------
ws_c = wb.create_sheet("Perusahaan & kasir", 5)
gud = {g["company_id_nama"]: g for g in R("gudang")}
c_rows = [
    ["PT KOKI", "—", "Induk", "WH", "Buat", "Induk semua perusahaan. Kasir 'Shop' (terakhir dipakai Juni 2021) tidak dibuat."],
    *[[c, "Obonk", "Operasional", gud.get(c, {}).get("code", ""), "Buat", "Gudang, stok, pembelian, HPP."] for c in OBONK],
    *[[f"POS {c}", "Obonk", "Penjualan (pajak)", gud.get(f"POS {c}", {}).get("code", ""), "Buat", "Kasir dan penjualan."] for c in OBONK],
    *[[c, "Bebek H. Slamet", "Operasional", gud.get(c, {}).get("code", ""), "Buat", "Gudang, stok, pembelian, HPP."] for c in BEBEK],
    ["POS BEBEK H.SLAMET JATIWARINGIN", "Bebek H. Slamet", "Penjualan (pajak)", "PBJT", "Buat", "Kasir dan penjualan."],
    ["POS BEBEK H.SLAMET KARTINI", "Bebek H. Slamet", "Penjualan (pajak)", "PBKR", "Buat", "Kasir 'BACKDATE' tidak dibuat (sudah tidak perlu)."],
    ["OBONK BATAM", "Obonk", "Operasional", "OBATA", "Jangan buat", "Outlet sudah tutup."],
]
c_rows[0][3] = "WH"
for row in c_rows:
    if row[0] == "OBONK BUARAN":
        row[5] += " Kasir 'OBONK BUARAN' di perusahaan ini nonaktif; penjualan lewat POS OBONK BUARAN."
    if row[0] == "BEBEK H.SLAMET BUARAN":
        row[5] = "Gudang, stok, pembelian, HPP. Berjualan lewat kasir di perusahaan ini sendiri (tanpa perusahaan POS); kasir 'POS BEBEK H.SLAMET RAWAMANGUN' diganti nama menjadi Bebek Buaran (dulu Rawamangun)."
tabel(ws_c, ["Perusahaan", "Brand", "Peran", "Kode gudang Odoo 12", "Rencana Odoo 20", "Catatan"], c_rows,
      [36, 16, 18, 12, 14, 80])
for i in range(2, len(c_rows) + 2):
    ws_c[f"F{i}"].alignment = wrap

# ---------- Petunjuk ----------
ws_i = wb.create_sheet("Petunjuk", 0)
ws_i.column_dimensions["A"].width = 30
for col in "BCDEFG":
    ws_i.column_dimensions[col].width = 14
ws_i["A1"] = "Rekomendasi pembersihan data Odoo 12 → Odoo 20"
ws_i["A1"].font = f_title
info = [
    "Sumber: ekspor hanya-baca Odoo 12 (obonk.clouderp.id), 13 Nov 2026. Odoo 12 tidak diubah.",
    "Tujuan: memilih data induk yang dipindah ke Odoo 20: produk, satuan, kategori, supplier, dan HPP per outlet.",
    "Riwayat transaksi dan jurnal tidak dipindah; tetap bisa dilihat di Odoo 12.",
    "",
    "Cara mengisi:",
    "1. Buka tab Produk. Saring kolom 'Rekomendasi' atau 'Kelompok usulan' untuk mengerjakan per bagian.",
    "2. Isi kolom berwarna kuning (judul oranye): 'Keputusan back office' dari daftar pilihan, dan 'Catatan' bila perlu.",
    "   Setuju = ikuti rekomendasi. Ubah = jelaskan di catatan (mis. satuan lain). Jangan impor = produk tidak dibawa.",
    "3. Tab HPP kosong: isi 'HPP yang benar (Rp)' untuk bahan yang ada stoknya tetapi HPP-nya Rp 0 di outlet itu.",
    "4. Tab Kategori, Satuan, dan Supplier diisi dengan cara yang sama.",
    "5. Tab Perusahaan & kasir: rencana 14 perusahaan Odoo 20 sesuai keputusan (pola Odoo 12, tanpa Obonk Batam).",
    "",
    "Contoh baris terisi (tab Produk):",
]
r = 2
for t in info:
    ws_i.cell(row=r, column=1, value=t).font = f_bold if t.endswith(":") else f_norm
    r += 1
contoh = [["Nama produk", "Rekomendasi", "Usulan satuan", "Keputusan back office", "Catatan back office"],
          ["BUNCIS KG (SOLO)", "Impor", "kg, isi 1", "Ubah (tulis di catatan)", "Gabung dengan BUNCIS KG (JKT), satuan kg"]]
for i, row in enumerate(contoh):
    for j, v in enumerate(row):
        cell = ws_i.cell(row=r + i, column=1 + j, value=v)
        cell.font = f_head if i == 0 else f_norm
        if i == 0:
            cell.fill = fill_head
        elif j >= 3:
            cell.fill = fill_isi
r += 4
ws_i.cell(row=r, column=1, value="Ringkasan produk aktif (dihitung otomatis dari tab Produk)").font = f_bold
r += 1
reks = ["Impor", "Arsipkan", "Periksa"]
heads = ["Kelompok usulan"] + reks + ["Jumlah", "Sudah diputuskan", "Progres"]
for j, h in enumerate(heads):
    cell = ws_i.cell(row=r, column=1 + j, value=h)
    cell.font = f_head
    cell.fill = fill_head
first = r + 1
L_kep = get_column_letter(c_kep)
for k in ["Bahan distok", "Menu dijual", "Perlengkapan", "Biaya / jasa", "Lain-lain"]:
    r += 1
    ws_i.cell(row=r, column=1, value=k).font = f_norm
    for j, rek in enumerate(reks):
        ws_i.cell(row=r, column=2 + j, value=f'=COUNTIFS(Produk!$G$2:$G${n + 1},$A{r},Produk!$I$2:$I${n + 1},"{rek}")')
    ws_i.cell(row=r, column=5, value=f"=COUNTIF(Produk!$G$2:$G${n + 1},$A{r})")
    ws_i.cell(row=r, column=6, value=f'=COUNTIFS(Produk!$G$2:$G${n + 1},$A{r},Produk!${L_kep}$2:${L_kep}${n + 1},"<>")')
    ws_i.cell(row=r, column=7, value=f"=IF(E{r}=0,0,F{r}/E{r})")
r += 1
ws_i.cell(row=r, column=1, value="Total").font = f_bold
for j in range(2, 7):
    L = get_column_letter(j)
    ws_i.cell(row=r, column=j, value=f"=SUM({L}{first}:{L}{r - 1})").font = f_bold
ws_i.cell(row=r, column=7, value=f"=IF(E{r}=0,0,F{r}/E{r})").font = f_bold
for row in ws_i.iter_rows(min_row=first, max_row=r, min_col=2, max_col=7):
    for cell in row:
        cell.number_format = "0%" if cell.column == 7 else "#,##0;-#,##0;-"
        if cell.font != f_bold:
            cell.font = f_norm
r += 2
notes = [
    "Catatan cara rekomendasi dibuat (otomatis, perlu ditinjau manusia):",
    "• Kelompok dari kategori Odoo 12. Kategori berakhiran MANUAL/NEW diusulkan digabung ke kategori dasarnya.",
    "• Bahan 'dipakai' bila punya HPP atau stok di salah satu outlet aktif (Obonk Solo, Bali, Buaran, Jatiwaringin; Bebek Jatiwaringin, Buaran, Kartini).",
    "• Usulan satuan dibaca dari nama produk (mis. '160 gr', 'PACK 1 KG', 'BUNCIS KG'). Daging porsi tetap dihitung per potong. 'Perlu cek' = nama tidak menyebut ukuran.",
    "• HPP per outlet diambil dari Odoo 12 per perusahaan. HPP Rp 0 belum tentu salah bila outlet itu memang tidak memakai bahan tersebut.",
    "• Supplier dengan nama sama di beberapa perusahaan diusulkan digabung menjadi satu kontak; di Odoo 20 kontak bisa dipakai bersama semua perusahaan.",
    "• Menu kasir perlu resep (BoM kit) di Odoo 20; Odoo 12 tidak memakai BoM. Resep akan disusun terpisah.",
]
for t in notes:
    ws_i.cell(row=r, column=1, value=t).font = f_bold if t.endswith(":") else f_norm
    r += 1

for wsx in wb.worksheets:
    wsx.sheet_view.zoomScale = 100
# openpyxl tidak menyimpan hasil rumus; Excel/Numbers menghitung semuanya saat file dibuka.
wb.calculation.fullCalcOnLoad = True
wb.save(OUT)
print(OUT)
print("produk", n, "| hpp kosong", len(h_rows), "| kategori", len(k_rows), "| satuan", len(s_rows), "| supplier", len(p_rows))
