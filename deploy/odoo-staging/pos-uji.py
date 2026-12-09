# Kasir restoran uji untuk QR order (POS P1). Dijalankan di Odoo 20 staging lewat odoo shell, aman diulang:
#   docker exec koki-odoo odoo -d koki_staging -i point_of_sale,pos_restaurant --no-http --stop-after-init
#   docker exec -i koki-odoo odoo shell -d koki_staging --no-http < pos-uji.py
#   docker restart koki-odoo
# Isi: kasir "POS OBONK SOLO" mode restoran (Lantai 1, meja 1-10, tunai, tanpa printer dapur), pajak PB1 10%,
# kategori POS, pilihan Kematangan dan Saus, menu "UJI ...", satu paket (combo), daftar harga Obonk Solo,
# dan hak Point of Sale: User untuk user integrasi. Perusahaan anak memakai jurnal dan pajak induk (PT Koki).
root = env.ref('base.main_company')
# Sejak 9 Des 2026 kasir Obonk Solo di perusahaan OBONK SOLO (satu perusahaan per outlet, pindah-kasir-solo.py).
solo = env['res.company'].search([('name', '=', 'OBONK SOLO')], limit=1)
assert solo, 'Perusahaan OBONK SOLO belum ada (jalankan koki-odoo-datauji)'


def find_or_create(model, domain, values):
    return env[model].search(domain, limit=1) or env[model].create(values)


Root = env['account.tax'].with_company(root)
pb1 = Root.search([('name', '=', 'PB1 10%'), ('company_id', '=', root.id)], limit=1) or Root.create({
    'name': 'PB1 10%', 'amount': 10, 'amount_type': 'percent', 'type_tax_use': 'sale',
    'company_id': root.id, 'price_include_override': 'tax_excluded'})

categ = {n: find_or_create('pos.category', [('name', '=', n)], {'name': n, 'sequence': i})
         for i, n in enumerate(['Steak', 'Snack', 'Minuman'], start=1)}


def attribute(name, values):
    a = env['product.attribute'].search([('name', '=', name)], limit=1)
    if not a:
        a = env['product.attribute'].create({'name': name, 'create_variant': 'no_variant', 'display_type': 'radio',
                                             'value_ids': [(0, 0, {'name': v}) for v in values]})
    return a


doneness = attribute('Kematangan', ['Medium Rare', 'Medium', 'Well Done'])
sauce = attribute('Saus', ['BBQ', 'Mushroom', 'Black Pepper'])

Tmpl = env['product.template'].with_company(solo)


def menu(name, price, category, options=()):
    t = Tmpl.search([('name', '=', name)], limit=1)
    if t:
        return t
    t = Tmpl.create({
        'name': name, 'type': 'consu', 'sale_ok': True, 'purchase_ok': False, 'available_in_pos': True,
        'list_price': price, 'pos_categ_ids': [(6, 0, [categ[category].id])], 'taxes_id': [(6, 0, [pb1.id])],
        'attribute_line_ids': [(0, 0, {'attribute_id': a.id, 'value_ids': [(6, 0, a.value_ids.ids)]}) for a in options],
    })
    for v in t.attribute_line_ids.product_template_value_ids:
        if v.name == 'Black Pepper':
            v.price_extra = 5000
    return t


sirloin = menu('UJI Sirloin Wagyu', 185000, 'Steak', (doneness, sauce))
tenderloin = menu('UJI Tenderloin Lokal', 145000, 'Steak', (doneness, sauce))
chicken = menu('UJI Chicken Steak', 65000, 'Steak', (sauce,))
fries = menu('UJI French Fries', 30000, 'Snack')
wings = menu('UJI Chicken Wings', 35000, 'Snack')
tea = menu('UJI Teh Manis Es', 12000, 'Minuman')
orange = menu('UJI Jus Jeruk', 25000, 'Minuman')
coffee = menu('UJI Kopi Susu', 22000, 'Minuman')

combo = find_or_create('product.combo', [('name', '=', 'UJI Pilihan Minuman')], {
    'name': 'UJI Pilihan Minuman',
    'combo_item_ids': [(0, 0, {'product_id': p.product_variant_id.id, 'extra_price': 0}) for p in (tea, orange)]})
if not Tmpl.search([('name', '=', 'UJI Paket Chicken + Minum')], limit=1):
    Tmpl.create({'name': 'UJI Paket Chicken + Minum', 'type': 'combo', 'combo_ids': [(6, 0, [combo.id])],
                 'available_in_pos': True, 'sale_ok': True, 'list_price': 70000,
                 'pos_categ_ids': [(6, 0, [categ['Steak'].id])], 'taxes_id': [(6, 0, [pb1.id])]})

pricelist = env['product.pricelist'].search([('name', '=', 'Harga Obonk Solo')], limit=1) or env['product.pricelist'].create({
    'name': 'Harga Obonk Solo', 'company_id': solo.id, 'currency_id': solo.currency_id.id,
    'item_ids': [(0, 0, {'applied_on': '1_product', 'product_tmpl_id': sirloin.id, 'compute_price': 'fixed', 'fixed_price': 179000}),
                 (0, 0, {'applied_on': '1_product', 'product_tmpl_id': tea.id, 'compute_price': 'fixed', 'fixed_price': 10000})]})

Journal = env['account.journal'].with_company(solo)
cash_journal = Journal.search([('type', '=', 'cash'), ('company_id', 'parent_of', solo.id)], limit=1)
cash = env['pos.payment.method'].search([('name', '=', 'Tunai'), ('company_id', '=', solo.id)], limit=1) or \
    env['pos.payment.method'].with_company(solo).create({'name': 'Tunai', 'type': 'cash', 'journal_id': cash_journal.id, 'company_id': solo.id})

Config = env['pos.config'].with_company(solo)
config = Config.search([('name', '=', 'POS OBONK SOLO'), ('company_id', '=', solo.id)], limit=1) or Config.create({
    'name': 'POS OBONK SOLO', 'company_id': solo.id, 'module_pos_restaurant': True,
    'payment_method_ids': [(6, 0, [cash.id])], 'use_pricelist': True, 'pricelist_id': pricelist.id,
    'available_pricelist_ids': [(6, 0, [pricelist.id])], 'iface_tax_included': 'total'})

floor = env['restaurant.floor'].search([('name', '=', 'Lantai 1'), ('pos_config_ids', 'in', config.ids)], limit=1) or \
    env['restaurant.floor'].create({'name': 'Lantai 1', 'pos_config_ids': [(6, 0, config.ids)]})
for n in range(1, 11):
    if not env['restaurant.table'].search([('floor_id', '=', floor.id), ('table_number', '=', n)], limit=1):
        env['restaurant.table'].create({'floor_id': floor.id, 'table_number': n, 'seats': 4})
# Mode restoran membuat denah bawaan bernama kasir dengan satu meja; diarsipkan agar meja 1 tidak dobel.
for other in env['restaurant.floor'].search([('pos_config_ids', 'in', config.ids), ('id', '!=', floor.id)]):
    other.table_ids.write({'active': False})
    other.active = False

integration = env['res.users'].search([('login', '=', 'integrasi-koki-resto')], limit=1)
if integration:
    integration.write({'group_ids': [(4, env.ref('point_of_sale.group_pos_user').id)]})

env['ir.config_parameter'].sudo().set_str('koki.pos_uji', '1')
env.cr.commit()
print('Siap:', config.name, '#', config.id, '| meja', len(floor.table_ids), '| menu',
      Tmpl.search_count([('name', '=like', 'UJI %'), ('available_in_pos', '=', True)]),
      '| integrasi POS user:', bool(integration))
