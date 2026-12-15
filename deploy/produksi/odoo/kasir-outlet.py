# Kasir restoran satu outlet di Odoo 20 produksi: sumber menu, harga, dan meja untuk aplikasi (odoo:sinkron-menu),
# dan kasir outlet itu setelah pindah dari Odoo 12. Aman diulang; tanpa JALANKAN=1 hanya uji kering.
#
#   ssh root@<server> 'docker exec -i -e PERUSAHAAN="OBONK SOLO" -e JUMLAH=45 koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/kasir-outlet.py
#   ssh root@<server> 'docker exec -i -e PERUSAHAAN="OBONK SOLO" -e JUMLAH=45 -e JALANKAN=1 koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/kasir-outlet.py
#
# PERUSAHAAN  nama perusahaan outlet (dari perusahaan.py), wajib.
# JUMLAH      jumlah meja (nomor 1..JUMLAH); meja yang sudah ada tidak diubah. Tanpa JUMLAH meja tidak disentuh.
# KURSI       kursi tiap meja baru (bawaan 4).
# KASIR       nama kasir (bawaan "POS <PERUSAHAAN>", mis. "POS OBONK SOLO" yang dicari menu-solo.py).
# DAFTAR_HARGA nama daftar harga kasir (bawaan "Harga <Perusahaan>", mis. "Harga Obonk Solo").
#
# Isi, sama dengan kasir Obonk Solo di staging tanpa data uji:
# - pajak "PB1 10%" di luar harga, milik PT Koki dan dipakai bersama cabang;
# - jurnal Tunai (kas) dan QRIS (bank) milik outlet, metode bayar Tunai, QRIS, dan Akun Saldo. Tunai harus memakai
#   jurnal kas perusahaan kasir sendiri (temuan staging 8 Des 2026);
# - daftar harga outlet (kosong; diisi skrip menu) dan kasir mode restoran yang menampilkan harga sebelum pajak,
#   tanpa printer dapur (syarat tagihan dari aplikasi);
# - denah "Lantai 1" dengan meja 1..JUMLAH; denah bawaan kasir baru diarsipkan.
# Sesi kasir tidak dibuka: selama kasir outlet masih Odoo 12, aplikasi tidak mengirim tagihan ke sini.
# Sesudahnya: deploy/odoo-staging/susun-meja.py (posisi meja di denah), skrip menu outlet, lalu di aplikasi
# php artisan odoo:sinkron-outlet dan odoo:sinkron-menu.
import os

JALANKAN = os.environ.get('JALANKAN') == '1'
NAMA = os.environ.get('PERUSAHAAN', '').strip()
if not NAMA:
    raise SystemExit('Isi PERUSAHAAN, mis. -e PERUSAHAAN="OBONK SOLO".')
KASIR = os.environ.get('KASIR') or f'POS {NAMA}'
DAFTAR_HARGA = os.environ.get('DAFTAR_HARGA') or f'Harga {NAMA.title()}'
JUMLAH = int(os.environ.get('JUMLAH', '0'))
KURSI = int(os.environ.get('KURSI', '4'))
LANTAI = 'Lantai 1'

root = env.ref('base.main_company')
co = env['res.company'].sudo().search([('name', '=', NAMA)], limit=1)
if not co:
    raise SystemExit(f'Perusahaan {NAMA} tidak ada (jalankan perusahaan.py dulu).')

# PB1 belongs to the parent company and is shared with its branches.
Tax = env['account.tax'].sudo().with_company(root)
pb1 = Tax.search([('name', '=', 'PB1 10%'), ('company_id', '=', root.id)], limit=1)
if not pb1:
    pb1 = Tax.create({'name': 'PB1 10%', 'amount': 10, 'amount_type': 'percent', 'type_tax_use': 'sale',
                      'company_id': root.id, 'price_include_override': 'tax_excluded'})
    print('pajak dibuat: PB1 10% (belum punya akun hutang PB1: dipasang finance sebelum kasir dipakai)')

env = env(context=dict(env.context, allowed_company_ids=[co.id]))
Journal = env['account.journal'].sudo()


def journal(code, name, kind):
    found = Journal.search([('code', '=', code), ('company_id', '=', co.id)], limit=1)
    if not found:
        found = Journal.create({'name': name, 'code': code, 'type': kind, 'company_id': co.id})
        print('jurnal dibuat:', name, kind)
    return found


Method = env['pos.payment.method'].sudo().with_context(active_test=False)
methods = Method
for name, journal_id, kind in [('Tunai', journal('TUNAI', 'Tunai', 'cash').id, 'cash'),
                               ('QRIS', journal('QRIS', 'QRIS', 'bank').id, 'bank'),
                               ('Akun Saldo', False, 'pay_later')]:
    method = Method.search([('name', '=', name), ('company_id', '=', co.id)], limit=1)
    if not method:
        method = Method.create({'name': name, 'company_id': co.id, 'journal_id': journal_id, 'type': kind})
        print('metode bayar dibuat:', name)
    methods |= method

Pricelist = env['product.pricelist'].sudo()
pricelist = Pricelist.search([('name', '=', DAFTAR_HARGA)], limit=1)
if not pricelist:
    pricelist = Pricelist.create({'name': DAFTAR_HARGA, 'company_id': co.id, 'currency_id': co.currency_id.id})
    print('daftar harga dibuat:', DAFTAR_HARGA)
elif pricelist.company_id and pricelist.company_id != co:
    raise SystemExit(f'Daftar harga {DAFTAR_HARGA} milik {pricelist.company_id.name}, bukan {NAMA}.')

Config = env['pos.config'].sudo()
config = Config.search([('company_id', '=', co.id), ('module_pos_restaurant', '=', True)], limit=1)
new_cashier = not config
if new_cashier:
    config = Config.with_company(co).create({
        'name': KASIR, 'company_id': co.id, 'module_pos_restaurant': True,
        'payment_method_ids': [(6, 0, methods.ids)], 'use_pricelist': True, 'pricelist_id': pricelist.id,
        'available_pricelist_ids': [(6, 0, [pricelist.id])], 'iface_tax_included': 'subtotal'})
    print('kasir dibuat:', config.name, '#', config.id, '| gudang', config.picking_type_id.display_name,
          '| jurnal penjualan', config.journal_id.code, config.journal_id.company_id.name)
elif config.name != KASIR:
    raise SystemExit(f'{NAMA} sudah punya kasir restoran bernama "{config.name}", bukan "{KASIR}". Isi KASIR dengan nama itu.')

Floor = env['restaurant.floor'].sudo()
floor = Floor.search([('name', '=', LANTAI), ('pos_config_ids', 'in', config.ids)], limit=1)
if not floor:
    floor = Floor.create({'name': LANTAI, 'pos_config_ids': [(6, 0, config.ids)]})
    print('denah dibuat:', LANTAI)
if new_cashier:
    # Restaurant mode gives a new cashier a floor of its own with one table; archived so table 1 is not doubled.
    for other in Floor.search([('pos_config_ids', 'in', config.ids), ('id', '!=', floor.id)]):
        other.table_ids.write({'active': False})
        other.active = False
        print('denah bawaan diarsipkan:', other.name)

Table = env['restaurant.table'].sudo().with_context(active_test=False)
existing = {t.table_number: t for t in Table.search([('floor_id', '=', floor.id)])}
added, revived = [], []
for number in range(1, JUMLAH + 1):
    table = existing.get(number)
    if not table:
        Table.create({'floor_id': floor.id, 'table_number': number, 'seats': KURSI})
        added.append(number)
    elif not table.active:
        table.active = True
        revived.append(number)
if added or revived:
    print('meja dibuat:', len(added), '| diaktifkan lagi:', revived)

active = Table.search_count([('floor_id', '=', floor.id), ('active', '=', True)])
print('\nHasil:', config.name, '#', config.id, 'di', config.company_id.name, '| meja aktif', active,
      '| bayar', [(m.name, m.journal_id.code or '-') for m in config.payment_method_ids],
      '| daftar harga', config.pricelist_id.name, '| harga tampil', config.iface_tax_included,
      '| pajak', pb1.name)
if not active:
    print('Belum ada meja: jalankan lagi dengan JUMLAH, atau tambah lewat Meja & QR di aplikasi.')

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Berikutnya: susun-meja.py, skrip menu outlet, lalu sinkron outlet dan menu di aplikasi.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
