# Pindahkan kasir Obonk Solo dari perusahaan POS OBONK SOLO ke OBONK SOLO (keputusan 9 Des 2026: satu perusahaan per
# outlet, stok dan penjualan di cabang yang sama). Aman diulang.
#
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/pindah-kasir-solo.py
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/pindah-kasir-solo.py
#
# Tanpa JALANKAN=1 hanya uji kering: semua langkah dijalankan lalu dibatalkan.
#
# Kasir baru bernama sama ("POS OBONK SOLO") di perusahaan OBONK SOLO, dengan pengaturan kasir lama (tampilan harga,
# posisi fiskal, daftar harga, struk, tip). Kasir dibuat baru, bukan mengganti perusahaan kasir lama, karena sesi,
# jurnal, dan gudang kasir lama terikat ke perusahaan lama:
# 1. Sesi kasir lama ditutup (ditolak bila masih ada tagihan terbuka).
# 2. Jurnal Tunai (kas) dan QRIS (bank) milik OBONK SOLO, metode bayar Tunai, QRIS, dan Akun Saldo.
#    Jurnal penjualan kasir boleh milik PT Koki: jurnal yang dibuat dari cabang tetap tercatat atas nama cabang.
# 3. Daftar harga kasir pindah ke OBONK SOLO.
# 4. Lantai beserta mejanya pindah ke kasir baru (id meja tetap, jadi kode QR aplikasi tidak berubah).
# 5. Kasir lama diberi akhiran "(lama)" dan diarsipkan; logo perusahaan lama disalin ke OBONK SOLO (struk).
# 6. Perusahaan lama diberi akhiran "(tidak dipakai)" tapi tidak diarsipkan: tagihan uji lama tetap terbaca
#    (odoo:cek-tagihan) dan odoo:sinkron-outlet tidak lagi mengenalinya sebagai perusahaan POS Obonk Solo.
# 7. Sesi kasir baru dibuka (BUKA_SESI=0 untuk tidak membuka), supaya tagihan QR bisa langsung masuk.
# Sesudahnya di aplikasi: php artisan odoo:sinkron-outlet, lalu odoo:sinkron-menu.
import os

JALANKAN = os.environ.get('JALANKAN') == '1'
BUKA_SESI = os.environ.get('BUKA_SESI', '1') == '1'
KASIR = 'POS OBONK SOLO'
LAMA, BARU = 'POS OBONK SOLO', 'OBONK SOLO'
TIDAK_DIPAKAI = ' (tidak dipakai)'

C = env['res.company'].sudo()
new_co = C.search([('name', '=', BARU)], limit=1)
old_co = C.search([('name', 'in', [LAMA, LAMA + TIDAK_DIPAKAI])], limit=1)
if not new_co:
    raise SystemExit(f'Perusahaan {BARU} tidak ada.')
env = env(context=dict(env.context, allowed_company_ids=new_co.ids + old_co.ids))
Config = env['pos.config'].sudo().with_context(active_test=False)
old = Config.search([('company_id', '=', old_co.id), ('module_pos_restaurant', '=', True)], order='active desc, id', limit=1) if old_co else Config
new = Config.search([('company_id', '=', new_co.id), ('module_pos_restaurant', '=', True), ('active', '=', True)], limit=1)
print('kasir lama:', old.name or '-', '| kasir baru:', new.name or '(dibuat)')

# 1. Close the old cashier's session.
for session in old.session_ids.filtered(lambda s: s.state != 'closed'):
    drafts = session.order_ids.filtered(lambda o: o.state == 'draft')
    if drafts:
        raise SystemExit(f'Sesi {session.name} masih punya {len(drafts)} tagihan terbuka (meja '
                         f'{", ".join(str(o.table_id.table_number) for o in drafts)}). Bayar atau batalkan dulu di kasir.')
    result = session.close_session_from_ui()
    if session.state != 'closed':
        raise SystemExit(f'Sesi {session.name} gagal ditutup: {result}')
    print('sesi ditutup:', session.name)

# 2. Cash and bank journals of OBONK SOLO, and the payment methods.
Journal = env['account.journal'].sudo()


def journal(code, name, kind):
    found = Journal.search([('code', '=', code), ('company_id', '=', new_co.id)], limit=1)
    if not found:
        found = Journal.create({'name': name, 'code': code, 'type': kind, 'company_id': new_co.id})
        print('jurnal dibuat:', name, kind)
    return found


Method = env['pos.payment.method'].sudo().with_context(active_test=False)
methods = Method
for name, journal_id, kind in [('Tunai', journal('TUNAI', 'Tunai', 'cash').id, 'cash'),
                               ('QRIS', journal('QRIS', 'QRIS', 'bank').id, 'bank'),
                               ('Akun Saldo', False, 'pay_later')]:
    method = Method.search([('name', '=', name), ('company_id', '=', new_co.id)], limit=1)
    if not method:
        method = Method.create({'name': name, 'company_id': new_co.id, 'journal_id': journal_id, 'type': kind})
        print('metode bayar dibuat:', name)
    elif not method.active:
        method.active = True
    methods |= method

# 3. The cashier's price lists.
source = new or old
pricelists = source.available_pricelist_ids | source.pricelist_id
for pricelist in pricelists.filtered(lambda p: p.company_id and p.company_id != new_co):
    print('daftar harga pindah:', pricelist.name, pricelist.company_id.name, '->', BARU)
    pricelist.company_id = new_co

# 4-5. The new cashier, with the old cashier's settings.
if not new:
    if old.name == KASIR:
        old.name = KASIR + ' (lama)'
    skip = {'name', 'active', 'uuid', 'access_token', 'last_data_change', 'company_id', 'currency_id'}
    vals = {}
    for fname, field in old._fields.items():
        if (field.store and not field.compute and not field.related and fname not in skip and not fname.startswith('self_ordering')
                and field.type in ('boolean', 'selection', 'integer', 'float', 'monetary', 'char', 'text', 'html', 'binary')):
            vals[fname] = field.convert_to_write(old[fname], old)
    for fname in ('default_fiscal_position_id', 'tip_product_id', 'iface_available_categ_ids'):
        vals[fname] = old._fields[fname].convert_to_write(old[fname], old)
    vals.update({
        'name': KASIR, 'company_id': new_co.id, 'module_pos_restaurant': True,
        'use_pricelist': bool(old.use_pricelist or old.pricelist_id), 'pricelist_id': old.pricelist_id.id,
        'available_pricelist_ids': [(6, 0, pricelists.ids)], 'payment_method_ids': [(6, 0, methods.ids)],
    })
    new = env['pos.config'].sudo().with_company(new_co).create(vals)
    print('kasir dibuat:', new.name, '#', new.id, '| gudang', new.picking_type_id.display_name, '| jurnal', new.journal_id.code,
          new.journal_id.company_id.name, '| posisi fiskal', new.default_fiscal_position_id.name or '-')
else:
    missing = methods - new.payment_method_ids
    if missing:
        new.payment_method_ids = [(4, m.id) for m in missing]

Floor = env['restaurant.floor'].sudo().with_context(active_test=False)
moved = Floor.search([('pos_config_ids', 'in', old.ids), ('active', '=', True)]) if old else Floor
for floor in moved:
    floor.pos_config_ids = [(3, old.id), (4, new.id)]
    print('lantai pindah:', floor.name, '|', len(floor.table_ids.filtered('active')), 'meja')
# Restaurant mode gives a new cashier a floor of its own with one table: archive it when the old floors came along.
for extra in Floor.search([('pos_config_ids', 'in', new.ids), ('active', '=', True), ('id', 'not in', moved.ids)]) if moved else Floor:
    extra.table_ids.write({'active': False})
    extra.active = False
    print('lantai bawaan diarsipkan:', extra.name, '|', len(extra.table_ids), 'meja')

if old.active:
    old.active = False
    print('kasir lama diarsipkan:', old.name)
if old_co.logo and old_co.name.startswith(LAMA):
    new_co.logo = old_co.logo
    print('logo', LAMA, '->', BARU)
if old_co and not old_co.name.endswith(TIDAK_DIPAKAI):
    old_co.name = LAMA + TIDAK_DIPAKAI
    print('perusahaan lama:', old_co.name)

# 7. Open the new cashier's session.
if BUKA_SESI and not new.session_ids.filtered(lambda s: s.state != 'closed'):
    session = env['pos.session'].sudo().with_company(new_co).create({'config_id': new.id, 'user_id': env.ref('base.user_admin').id})
    session.set_opening_control(0, 'Dibuka oleh pindah-kasir-solo.py')
    print('sesi dibuka:', session.name, session.state)

tables = Floor.search([('pos_config_ids', 'in', new.ids), ('active', '=', True)]).table_ids.filtered('active')
print('\nHasil:', new.name, '#', new.id, 'di', new.company_id.name, '| meja', len(tables),
      '| bayar', [(m.name, m.journal_id.code or '-', m.journal_id.company_id.name or '-') for m in new.payment_method_ids],
      '| daftar harga', [(p.name, p.company_id.name) for p in new.available_pricelist_ids],
      '| sesi', [(s.name, s.state) for s in new.session_ids.filtered(lambda s: s.state != 'closed')])

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Di aplikasi: php artisan odoo:sinkron-outlet lalu odoo:sinkron-menu. Kasir memuat ulang layar.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
