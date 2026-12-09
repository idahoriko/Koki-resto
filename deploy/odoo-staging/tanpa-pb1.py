# Hapus PB1 sementara di kasir Obonk Solo lewat posisi fiskal "Tanpa PB1", tanpa mengubah pajak produk. Aman diulang.
#
#   cd deploy/odoo-staging
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < tanpa-pb1.py
#
# Tanpa JALANKAN=1 hanya menampilkan rencana (uji kering, semua dibatalkan). Untuk menulis:
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < tanpa-pb1.py
# Untuk memasang PB1 lagi (posisi fiskal dilepas dari kasir, pajak 0% dan posisi fiskal dibiarkan):
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 -e KEMBALIKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < tanpa-pb1.py
#
# Odoo 20 tidak menghapus pajak lewat posisi fiskal, tetapi menggantinya: untuk setiap pajak penjualan di menu kasir
# (mis. "PB1 10%") dibuat pajak "<nama> dibebaskan 0%" yang menggantikannya (original_tax_ids) di posisi fiskal
# "Tanpa PB1", di perusahaan pemilik pajak (PT Koki, dipakai bersama cabang). Posisi fiskal itu menjadi bawaan kasir
# (default_fiscal_position_id). Kasir memuat ulang layar untuk memakainya; tagihan yang sudah terbuka tetap dengan pajak lamanya.
# Sesudahnya jalankan sinkron menu aplikasi (tombol "Sinkron dari Odoo" atau php artisan odoo:sinkron-menu): aplikasi
# membaca posisi fiskal kasir dan mengirim tagihan QR dengan pajak pengganti.
import os

PERUSAHAAN = 'OBONK SOLO'  # perusahaan kasir Obonk Solo sejak 9 Des 2026
POSISI = 'Tanpa PB1'
JALANKAN = os.environ.get('JALANKAN') == '1'
KEMBALIKAN = os.environ.get('KEMBALIKAN') == '1'

company = env['res.company'].sudo().search([('name', '=ilike', PERUSAHAAN)], limit=1)
if not company:
    raise SystemExit(f'Perusahaan {PERUSAHAAN} tidak ada.')
env = env(context=dict(env.context, allowed_company_ids=[company.id]))
config = env['pos.config'].sudo().search([('company_id', '=', company.id), ('module_pos_restaurant', '=', True)], limit=1)
if not config:
    raise SystemExit(f'Kasir restoran {PERUSAHAAN} tidak ada.')
Tax = env['account.tax'].sudo()
Position = env['account.fiscal.position'].sudo()

if KEMBALIKAN:
    print('kasir', config.name, ': posisi fiskal', config.default_fiscal_position_id.name or '-', '-> dilepas, PB1 berlaku lagi')
    config.default_fiscal_position_id = False
else:
    products = env['product.product'].sudo().search([('available_in_pos', '=', True), ('pos_categ_ids', '!=', False)])
    taxes = products.mapped('taxes_id').filtered(
        lambda t: t.company_id in company.parent_ids and t.type_tax_use == 'sale' and t.amount_type == 'percent' and t.amount)
    if not taxes:
        raise SystemExit('Menu kasir tidak memakai pajak penjualan; tidak ada yang dihapus.')

    # PB1 belongs to the parent company (PT Koki), shared with its branches: the fiscal position and the 0% taxes go
    # there too, but only this cashier uses them.
    owner = taxes[0].company_id
    position = Position.with_context(active_test=False).search([('name', '=', POSISI), ('company_id', '=', owner.id)], limit=1)
    if not position:
        position = Position.create({'name': POSISI, 'company_id': owner.id, 'auto_apply': False})
        print('posisi fiskal dibuat:', POSISI)
    position.active = True

    for tax in taxes:
        name = f'{tax.name} dibebaskan 0%'
        zero = Tax.with_context(active_test=False).search([('name', '=', name), ('company_id', '=', tax.company_id.id)], limit=1)
        if not zero:
            zero = tax.copy({'name': name, 'amount': 0.0, 'description': False, 'original_tax_ids': [(6, 0, tax.ids)]})
            print('pajak dibuat:', name)
        zero.write({'active': True, 'amount': 0.0, 'original_tax_ids': [(6, 0, tax.ids)], 'fiscal_position_ids': [(4, position.id)]})
        print(f'  {tax.name} ({len(products.filtered(lambda p: tax in p.taxes_id))} menu) -> {zero.name}')

    config.write({'default_fiscal_position_id': position.id, 'fiscal_position_ids': [(4, position.id)]})
    print('kasir', config.name, ': posisi fiskal bawaan', position.name, '| tax_map', position.tax_map)

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Muat ulang layar kasir, lalu sinkron menu di aplikasi.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
