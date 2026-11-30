"""Aturan bersama pembersihan data Odoo 12 -> Odoo 20, dipakai buat_rekomendasi.py (Excel untuk back office) dan
rencana_impor.py (file rencana untuk php artisan odoo:impor-data-induk), supaya rekomendasi dan impor tidak berbeda.
"""
import re

OBONK = ["OBONK SOLO", "OBONK BALI", "OBONK BUARAN", "OBONK JATIWARINGIN"]
BEBEK = ["BEBEK H.SLAMET JATIWARINGIN", "BEBEK H.SLAMET BUARAN", "BEBEK H.SLAMET KARTINI"]
OUTLETS = OBONK + BEBEK
SHORT = {"OBONK SOLO": "Obonk Solo", "OBONK BALI": "Obonk Bali", "OBONK BUARAN": "Obonk Buaran",
         "OBONK JATIWARINGIN": "Obonk Jatiwaringin", "BEBEK H.SLAMET JATIWARINGIN": "Bebek Jatiwaringin",
         "BEBEK H.SLAMET BUARAN": "Bebek Buaran", "BEBEK H.SLAMET KARTINI": "Bebek Kartini"}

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


def kunci_supplier(nama):
    """Nama supplier tanpa badan usaha dan tanda baca: "CV. Sumber Pangan" dan "SUMBER PANGAN" satu grup."""
    return re.sub(r"[^A-Z0-9]", "", re.sub(r"^(PT|CV|TOKO|UD)\.?\s+", "", nama.upper().strip()))


def usul_kategori(cat):
    """Kategori Odoo 12 berakhiran MANUAL/NEW digabung ke kategori dasarnya: "BEEF IMPORT MANUAL" -> "Beef Import"."""
    return re.sub(r"\s+(MANUAL|NEW)$", "", cat).title()
