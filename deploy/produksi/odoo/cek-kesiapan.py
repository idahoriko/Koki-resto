# Hanya baca: apakah Odoo 20 produksi siap menjadi buku resmi outlet (kasir, stok, dan jurnal pindah dari Odoo 12).
# Tidak mengubah apa pun; jalankan kapan saja, mis. setiap langkah "Sebelum 1 Januari" di deploy/produksi/README.md.
#
#   ssh root@<server> 'docker exec -i koki-odoo odoo shell -d koki --no-http --log-level=warn' < deploy/produksi/odoo/cek-kesiapan.py
#   ssh root@<server> 'docker exec -i -e PERUSAHAAN="OBONK SOLO" koki-odoo odoo shell -d koki --no-http --log-level=warn' < deploy/produksi/odoo/cek-kesiapan.py
#
# PERUSAHAAN memilih satu outlet; tanpa itu semua cabang PT Koki. "BELUM" = harus beres sebelum kasir outlet itu
# dipakai; "catatan" = periksa, tidak menghalangi.
import os

NAMA = os.environ.get('PERUSAHAAN', '').strip()
root = env.ref('base.main_company')
C = env['res.company'].sudo()
companies = C.search([('name', '=', NAMA)]) if NAMA else C.search([('parent_id', '=', root.id)], order='name')
if not companies:
    raise SystemExit(f'Perusahaan {NAMA} tidak ada.')
env = env(context=dict(env.context, allowed_company_ids=[root.id] + companies.ids))
blocking = {}


def check(company, ok, text, note=False):
    mark = 'ok     ' if ok else ('catatan' if note else 'BELUM  ')
    print(f'  [{mark}] {text}')
    if not ok and not note:
        blocking.setdefault(company, []).append(text)


print('== PT Koki (bersama)')
taxes = env['account.tax'].sudo().search([('type_tax_use', '=', 'sale'), ('name', '=ilike', 'PB1%'), ('amount', '>', 0),
                                          ('company_id', '=', root.id)])
for tax in taxes:
    accounts = tax.repartition_line_ids.filtered(lambda l: l.repartition_type == 'tax').account_id
    check('PT Koki', accounts and all(a.account_type == 'liability_current' for a in accounts),
          f'pajak {tax.name}: akun baris pajak {", ".join(a.code + " " + a.name for a in accounts) or "kosong (PB1 masuk Penjualan)"} (akuntansi.py)')
    check('PT Koki', tax.tax_group_id.name == 'PB1', f'pajak {tax.name}: grup pajak di struk "{tax.tax_group_id.name}"', note=True)
if not taxes:
    check('PT Koki', False, 'pajak PB1 belum ada (kasir-outlet.py)')
A = env['account.account'].sudo().with_company(root)
for code, name in [('51000020', 'Beban Waste Bahan'), ('51000030', 'Selisih Hitung Stok'), ('39000000', 'saldo awal')]:
    check('PT Koki', bool(A.search_count([('code', '=', code)])), f'akun {code} {name} (penilaian-perpetual.py)')
admin = env.ref('base.user_admin')
check('PT Koki', bool(getattr(admin, 'totp_enabled', False)), 'admin Odoo memakai verifikasi dua langkah')
finance = env['res.users'].sudo().search([('share', '=', False), ('id', 'not in', [admin.id, env.ref('base.user_root').id])]) \
    .filtered(lambda u: u.has_group('account.group_account_user') and 'integrasi' not in u.login)
check('PT Koki', bool(finance), f'user finance dengan fitur akuntansi penuh: {", ".join(finance.mapped("login")) or "-"}')
lock = root.fiscalyear_lock_date or (root.sale_lock_date if 'sale_lock_date' in root._fields else False)
check('PT Koki', bool(lock), f'tanggal kunci buku: {lock or "-"} (diisi setelah tutup bulan pertama)', note=True)

Location = env['stock.location'].sudo()
Product = env['product.product'].sudo()
for co in companies:
    print(f'\n== {co.name} (#{co.id})')
    company = co.with_company(co)
    check(co.name, (company.inventory_valuation, company.cost_method) == ('real_time', 'average'),
          f'persediaan perpetual AVCO: sekarang {company.inventory_valuation} {company.cost_method} (penilaian-perpetual.py)')
    for name, code in [('Scrap', '51000020'), ('Inventory adjustment', '51000030')]:
        location = Location.search([('company_id', '=', co.id), ('usage', '=', 'inventory'), ('name', '=', name)], limit=1)
        account = location.valuation_account_id
        if account.code == '39000000':
            check(co.name, False, f'lokasi {name}: akun saldo awal 39000000, kembalikan ke {code} setelah hitung awal disetujui', note=True)
        else:
            check(co.name, account.code == code, f'lokasi {name}: akun {account.code or "-"} (harus {code})')

    storable = Product.with_company(co).search([('is_storable', '=', True), ('company_id', 'in', [False, co.id])])
    costed = storable.filtered(lambda p: p.standard_price > 0)
    check(co.name, bool(storable), f'bahan distok: {len(storable)}, berbiaya di cabang ini: {len(costed)} (odoo:impor-data-induk)')
    quants = env['stock.quant'].sudo().search([('company_id', '=', co.id), ('location_id.usage', '=', 'internal'), ('quantity', '!=', 0)])
    check(co.name, bool(quants), f'stok awal: {len(quants)} baris stok (hitung stok awal dengan SALDO_AWAL=1)')

    config = env['pos.config'].sudo().search([('company_id', '=', co.id), ('module_pos_restaurant', '=', True)], limit=1)
    if not config:
        check(co.name, False, 'kasir restoran (kasir-outlet.py)')
        continue
    methods = config.payment_method_ids
    foreign = methods.filtered(lambda m: m.journal_id and m.journal_id.company_id != co)
    check(co.name, not foreign, f'kasir {config.name}: metode bayar {", ".join(m.name for m in methods)}'
          + (f'; jurnal perusahaan lain: {", ".join(foreign.mapped("name"))}' if foreign else ''))
    check(co.name, len(methods) > 3, 'metode bayar selain Tunai/QRIS/Akun Saldo (EDC kartu, ojol) sudah diputuskan finance', note=True)
    menu = env['product.template'].sudo().search([('available_in_pos', '=', True), ('company_id', 'in', [False, co.id])])
    items = env['product.pricelist.item'].sudo().search_count([('pricelist_id', '=', config.pricelist_id.id)])
    check(co.name, bool(menu) and bool(items), f'menu kasir: {len(menu)} menu, {items} harga di {config.pricelist_id.name or "-"}')
    kits = env['mrp.bom'].sudo().search([('type', '=', 'phantom'), ('product_tmpl_id', 'in', menu.ids)])
    check(co.name, bool(kits), f'resep (BoM kit): {len(kits)} dari {len(menu)} menu. Tanpa resep belum ada HPP saat tutup kasir (F3)', note=True)
    tables = env['restaurant.table'].sudo().search_count([('floor_id', 'in', config.floor_ids.ids), ('active', '=', True)])
    check(co.name, bool(tables), f'meja aktif: {tables}')
    check(co.name, not config.default_fiscal_position_id,
          f'tanpa posisi fiskal bawaan (sekarang {config.default_fiscal_position_id.name or "-"}; "Tanpa PB1" hanya untuk staging)')
    printers = config.printer_ids if 'printer_ids' in config._fields else []
    check(co.name, not printers, 'tanpa printer dapur di Odoo (syarat tagihan dari aplikasi)')
    users = env['res.users'].sudo().search([('share', '=', False), ('company_ids', 'in', co.id)]) \
        .filtered(lambda u: u.has_group('point_of_sale.group_pos_user') and u.id != admin.id and 'integrasi' not in u.login)
    check(co.name, bool(users), f'user kasir Odoo: {", ".join(users.mapped("login")) or "-"}')
    session = config.current_session_id
    check(co.name, True, f'sesi kasir: {session.name + " " + session.state if session else "belum dibuka"}', note=True)
    moves = env['account.move'].sudo().search([('company_id', '=', co.id), ('state', '=', 'posted')])
    check(co.name, True, f'jurnal diposting: {len(moves)}' + (f' (terawal {min(moves.mapped("date"))})' if moves else ''), note=True)

print('\n== Ringkasan')
if not blocking:
    print('Semua yang wajib sudah beres.')
for company, items in blocking.items():
    print(f'{company}: {len(items)} belum')
env.cr.rollback()
