"""Membaca Excel standar resep (C.P / cost product) menjadi JSON untuk `php artisan koki:impor-resep`.

    python3 tools/resep/baca_resep.py "STANDAR RESEP OBONK SOLO.xlsx" > storage/app/private/resep/obonk-solo.json

Bentuk Excel yang dibaca (sama di semua file outlet dan dapur pusat):
- Setiap resep = blok dengan baris judul `NO | ITEM | QTY | UNIT`, lalu satu bahan per baris. Satu lembar boleh punya
  beberapa kolom blok berdampingan (mis. "SIDE DISH LAMA" di kiri dan "SIDE DISH BARU" di kanan).
- Nama resep = teks di atas judul blok (sesudah bahan blok sebelumnya), digabung " · ". Judul lembar (C.P ...,
  nama outlet) dilewati; catatan ("UNTUK 2 BUNGKUS ...", "50 X 45 = 2250") menjadi catatan resep di atasnya.
  Lembar "Sheet1"/"Sheet2" dianggap coretan dan dilewati.
- Baris tanpa jumlah yang berakhir titik dua ("Condiment :", "Isinya :") = bagian di dalam resep.
- Baris "HASIL" = hasil satu resep (mis. HASIL | 1455 | GR); dipakai untuk olahan dan produksi dapur pusat.

Keluaran tidak berisi harga; biaya dihitung aplikasi dari biaya bahan Odoo. Excel dan JSON berisi resep (data bisnis):
simpan di storage/app/private/resep/, jangan di-commit.
"""

import json
import re
import sys
from pathlib import Path

import openpyxl
from openpyxl.utils import get_column_letter

HEAD_NO = {'NO', 'NO.', 'NO,'}
SHEET_TITLE = re.compile(r'^(C\s*\.?\s*P\b\.?|CP\.|COST PRODUCT|STANDAR(D)? RESEP)', re.I)
OUTLET_TITLE = re.compile(r'^(OBONK|BEBEK H\.? ?SLAMET|DAPUR PUSAT)\s+(SOLO|BALI|BUARAN|JATIWARINGIN|KARTINI|CIREBON|JAKARTA|PUSAT)\b', re.I)
VARIANT = re.compile(r'SIDE\s*DISH\s*(LAMA|BARU)', re.I)
NUMBER = re.compile(r'^\d+[.,]?$')
YIELD = re.compile(r'^(HASIL|YIELD)\b', re.I)
NOTE = re.compile(r'^(UNTUK|HASIL|YIELD)\b|=|^\d[\d\s.,]*[X×*]\s*\d|^[\d\s.,]+$', re.I)
LIST_MARK = re.compile(r'^([a-z]|\d+)[.)]\s+', re.I)
# What a batch makes, written under a recipe ("NASI MERAH 10 PORSI @ 165 GR", "10 KG BISA UNTUK 100 PORSI") or after
# its name ("NASI JERUK (5 PORSI)", "TEA 5 LITER").
AMOUNT = r'(\d+(?:[.,]\d+)?)\s*(PORSI|PCS|BUNGKUS|KG|GR|GRAM|LITER|LTR|ML)\b'
YIELD_NOTE = re.compile(r'\d\s*(PORSI|PCS|BUNGKUS)\b|BISA UNTUK|PORSI\s*@', re.I)
SECTION_TITLE = re.compile(r'^(SAUCE\s*(&|DAN)\s*)?CONDIMENTS?$', re.I)
DESCRIPTION = re.compile(r'^(BUAT|DIPAKAI|DIGUNAKAN)\b', re.I)
NAME_YIELD = re.compile(r'\s*(?:\(\s*(\d+(?:[.,]\d+)?)\s*(PORSI|PCS|BUNGKUS|KG|LITER|LTR)\s*\)|(\d+(?:[.,]\d+)?)\s*(PORSI|KG|LITER|LTR))\s*$', re.I)
SCRATCH_SHEET = re.compile(r'^Sheet\d*$', re.I)


def text(v):
    if v is None:
        return ''
    if isinstance(v, float) and v.is_integer():
        v = int(v)
    return ' '.join(str(v).split())


def number(v):
    if isinstance(v, bool):
        return None
    if isinstance(v, (int, float)):
        return float(v)
    s = text(v).replace(' ', '')
    if re.fullmatch(r'\d+([.,]\d+)?', s):
        return float(s.replace(',', '.'))
    return None


def book_name(path):
    name = Path(path).stem
    return re.sub(r'^STANDAR(D)?\s+RESEP\s+(PRODUKSI\s+)?', '', name, flags=re.I).strip()


def is_header_title(t, book, sheet):
    if SHEET_TITLE.match(t) or OUTLET_TITLE.match(t) or SECTION_TITLE.match(t):
        return True
    key = re.sub(r'[^A-Z0-9]', '', t.upper())
    return key in {re.sub(r'[^A-Z0-9]', '', x.upper()) for x in (book, sheet) if x}


def amount(t):
    # "@ 165 GR" is the size of one portion, not what the batch makes.
    m = re.search(AMOUNT, re.sub(r'@\s*\d+(?:[.,]\d+)?\s*[A-Z]*', '', t, flags=re.I), re.I)
    return {'qty': float(m.group(1).replace(',', '.')), 'unit': m.group(2).upper()} if m else None


def add_note(recipe, t):
    recipe['note'] = ' · '.join(filter(None, [recipe['note'], t]))
    if not recipe['yield'] and YIELD_NOTE.search(t):
        recipe['yield'] = amount(t)


def read_sheet(ws, book):
    raw = [list(r) + [None] * 8 for r in ws.iter_rows(values_only=True)]
    rows = [[text(v) for v in r] for r in raw]
    heads = {}
    for r, row in enumerate(rows):
        for c in range(len(row) - 4):
            if row[c].upper() in HEAD_NO and row[c + 1].upper() == 'ITEM':
                heads.setdefault(c, []).append(r)

    recipes = []
    for c, starts in sorted(heads.items()):
        # Version of the whole column ("OBONK SOLO (SIDE DISH LAMA)" above its first block).
        column_variant = None
        for k in range(0, starts[0]):
            m = VARIANT.search(' '.join(rows[k][c:c + 3]))
            if m:
                column_variant = 'Side dish ' + m.group(1).lower()
        previous = None  # the column's last recipe, for a note written under it
        last = -1
        for n, h in enumerate(starts):
            stop = starts[n + 1] if n + 1 < len(starts) else len(rows)
            titles = []  # (text, numbered)
            described = []  # what the recipe is for, written under its name ("BUAT FF, STRIP, NASI")
            variant = column_variant
            for k in range(last + 1, h):
                left, t = rows[k][c], rows[k][c + 1]
                if not t and left and not NUMBER.match(left):
                    t, left = left, ''
                if not t:
                    continue
                m = VARIANT.search(t)
                if m:
                    variant = 'Side dish ' + m.group(1).lower()
                    t = VARIANT.sub('', t).replace('()', '').strip(' -()')
                if not t or is_header_title(t, book, ws.title):
                    continue
                if titles and DESCRIPTION.match(t):
                    described.append(t)
                    continue
                if NOTE.search(t):
                    # A note under the previous recipe ("UNTUK 2 BUNGKUS TAHU ...", "50 X 45 = 2250").
                    if previous:
                        add_note(previous, t)
                    continue
                titles.append((t, bool(NUMBER.match(left))))
            # What the previous recipe makes, written under it and above this recipe's name.
            while len(titles) > 1 and previous and YIELD_NOTE.search(titles[0][0]):
                add_note(previous, titles.pop(0)[0])
            names = [LIST_MARK.sub('', t) for t, _ in titles]

            lines, section, recipe_yield = [], None, None
            for k in range(h + 1, stop):
                name, q, unit = rows[k][c + 1], raw[k][c + 2], rows[k][c + 3]
                if not name:
                    continue
                qty = number(q)
                if YIELD.match(name):
                    recipe_yield = {'qty': qty, 'unit': unit or None}
                    last = k
                    continue
                if qty is not None or unit or rows[k][c + 2]:
                    note = None if qty is not None else (rows[k][c + 2] or None)
                    extra = [x for x in rows[k][c + 4:c + 7] if x]
                    if extra:
                        note = ' · '.join(filter(None, [note] + extra))
                    lines.append({'name': name, 'qty': qty, 'unit': unit or None, 'section': section, 'note': note})
                    last = k
                elif re.search(r':\s*$', name):
                    section = name.rstrip(': ').strip()
            if not lines:
                last = h
                continue
            # What it makes, after its name ("TEA 5 LITER"), when no HASIL row says it; "... PACK ISI 2 KG" is the name
            # of the product it makes and stays.
            m = NAME_YIELD.search(names[-1]) if names else None
            rest = NAME_YIELD.sub('', names[-1]).strip() if m else ''
            if m and rest and not (recipe_yield and recipe_yield['qty']) and not re.search(r'\bISI$', rest, re.I):
                recipe_yield = {'qty': float((m.group(1) or m.group(3)).replace(',', '.')), 'unit': (m.group(2) or m.group(4)).upper()}
                names[-1] = rest
            previous = {
                'sheet': ws.title,
                'cell': f'{get_column_letter(c + 1)}{h + 1}',
                'name': ' · '.join(names) or f'Tanpa nama ({ws.title} {get_column_letter(c + 1)}{h + 1})',
                'variant': variant,
                'yield': recipe_yield if recipe_yield and recipe_yield['qty'] else None,
                'note': ' · '.join(described) or None,
                'lines': lines,
            }
            recipes.append(previous)
    return recipes


def read(path):
    book = book_name(path)
    wb = openpyxl.load_workbook(path, data_only=True)
    recipes = []
    for ws in wb.worksheets:
        if not SCRATCH_SHEET.match(ws.title):
            recipes += read_sheet(ws, book)
    # Same name twice in one sheet and version (e.g. "PANSEARED" with mushroom or black pepper sauce): name them
    # after the first ingredient only one of them has.
    groups = {}
    for r in recipes:
        groups.setdefault((r['sheet'], r['variant'], r['name']), []).append(r)
    for same in groups.values():
        if len(same) < 2:
            continue
        for r in same:
            others = {line['name'].upper() for o in same if o is not r for line in o['lines']}
            unique = [line['name'] for line in r['lines'] if line['name'].upper() not in others]
            # A sauce tells two plates apart best ("... PANSEARED (MUSHROOMS SAUCE ML)").
            unique.sort(key=lambda n: not re.search(r'SAUCE|SAUS|\bSC\b', n, re.I))
            own = unique[0] if unique else None
            if own:
                r['name'] += f' ({own})'
    return {'file': Path(path).name, 'book': book, 'recipes': recipes}


if __name__ == '__main__':
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    json.dump(read(sys.argv[1]), sys.stdout, ensure_ascii=False, indent=1)
    sys.stdout.write('\n')
