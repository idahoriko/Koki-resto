"""Harga ojol Obonk Solo (GrabFood, GoFood, ShopeeFood) dari daftar harga kasir Odoo 12, untuk QR ojol aplikasi.

Pakai:
    php artisan odoo12:ekspor --data=outlet_pos,menu_kasir,daftar_harga
    python3 tools/odoo12/harga_ojol.py storage/app/private/odoo12/<waktu> database/data/menu-obonk-solo-2025.json \
        database/data/harga-ojol-obonk-solo.json

Tiap menu draf dicocokkan dengan produk Odoo 12 seperti banding_menu.py (pilihan ukuran, rasa, atau saus dicoba sebagai
nama terpisah, mis. SIRLOIN MELTIQUE SMALL). Keluaran per platform: harga menu (sebelum PB1, seperti harga umum) dan
tambahan per pilihan ("Ukuran: Reguler" → selisih dengan pilihan termurah). Menu yang tidak ada di daftar harga ojol
tidak dijual lewat QR ojol. Dibaca `php artisan koki:harga-ojol`.
"""
import csv
import json
import re
import sys

if len(sys.argv) != 4:
    sys.exit("Pakai: python3 tools/odoo12/harga_ojol.py <folder ekspor> <menu json> <keluaran json>")
D = sys.argv[1].rstrip("/")
MENU = json.load(open(sys.argv[2], encoding="utf-8"))
R = lambda n: list(csv.DictReader(open(f"{D}/{n}.csv", encoding="utf-8")))
SINONIM = {"BARBEQUE": "BBQ", "CAPPUCCINO": "CAPPUCINO", "NASI": "NASI PUTIH", "JERUK": "JERUK PERAS", "MILKSHAKE": "MILK SHAKE"}
# Daftar harga ojol Obonk Solo di Odoo 12, menurut kata di namanya.
PLATFORM = {"grabfood": "Grab", "gofood": "Gojek", "shopeefood": "Shopee"}


def norm(name):
    return re.sub(r"[^A-Z0-9]", "", name.upper())


def ejaan(name):
    out = {name.upper()}
    for a, b in SINONIM.items():
        out |= {re.sub(rf"\b{a}\b", b, x) for x in list(out)}
    return {norm(x) for x in out}


nama_tmpl = {r["product_tmpl_id"]: r["name"] for r in R("menu_kasir")}
rows = R("daftar_harga")


def daftar(kata):
    ids = {r["pricelist_id"] for r in rows if "OBONK SOLO" in r["pricelist_id_nama"].upper() and kata.upper() in r["pricelist_id_nama"].upper()}
    if len(ids) != 1:
        sys.exit(f"Daftar harga {kata} Obonk Solo tidak tunggal: {ids}")
    pid = ids.pop()
    harga = {}
    for r in rows:
        if r["pricelist_id"] == pid and r["applied_on"] == "1_product" and r["compute_price"] == "fixed":
            harga[norm(r["product_tmpl_id_nama"] or nama_tmpl.get(r["product_tmpl_id"], ""))] = int(float(r["fixed_price"] or 0))
    return next(r["pricelist_id_nama"] for r in rows if r["pricelist_id"] == pid), harga


def opsi(item):
    for o in item.get("options", []):
        spec = MENU["options"][o] if isinstance(o, str) else o
        yield spec["name"], [(v, 0) if isinstance(v, str) else (v[0], v[1]) for v in spec["values"]]


def cari(harga, name):
    return next((harga[k] for k in ejaan(name) if k in harga), None)


out = {"source": "Daftar harga kasir Odoo 12 Obonk Solo (harga sebelum PB1)", "channels": {}}
for channel, kata in PLATFORM.items():
    nama, harga = daftar(kata)
    menu, missing = {}, []
    for cat in MENU["categories"]:
        for item in cat["items"]:
            sized = any(n == "Ukuran" for n, _ in opsi(item))
            p = None if sized else (cari(harga, item["name"]) or cari(harga, f"{item['name']} REGULER"))
            if p is not None:
                menu[item["name"]] = {"price": p}
                continue
            for opt_name, values in opsi(item):
                if opt_name not in ("Ukuran", "Rasa", "Saus"):
                    continue
                found = {v: cari(harga, f"{item['name']} {v}") or cari(harga, f"{v} {item['name']}") for v, _ in values}
                found = {v: p for v, p in found.items() if p is not None}
                if found:
                    base = min(found.values())
                    menu[item["name"]] = {"price": base, "extras": {f"{opt_name}: {v}": p - base for v, p in found.items()},
                                          "only": opt_name if len(found) < len(values) else None}
                    break
            else:
                missing.append(item["name"])
    out["channels"][channel] = {"pricelist": nama, "items": menu}
    print(f"{channel}: {len(menu)} menu ({nama}); tidak ada di daftar ojol: {len(missing)}")
json.dump(out, open(sys.argv[3], "w", encoding="utf-8"), ensure_ascii=False, indent=1)
