# Draf menu sungguhan Obonk Solo (P6) di Odoo 20 staging, dari e-menu Solo 2025 (Obonk + Senyawa) di
# database/data/menu-obonk-solo-2025.json. Dijalankan lewat odoo shell, aman diulang (external ID
# __import__.koki_menu_solo_*). File JSON ditempelkan di depan skrip sebagai MENU_JSON:
#
#   cd deploy/odoo-staging
#   { printf 'MENU_JSON = r"""'; cat ../../database/data/menu-obonk-solo-2025.json; printf '"""\n'; cat menu-solo.py; } \
#     | ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http'
#
# Isi:
# - kategori POS menurut urutan e-menu;
# - pilihan tanpa varian (Kematangan, Saus, Ukuran, Rasa, Penyajian, Suhu) dengan tambahan harga (Ukuran Reguler),
#   dan catatan cepat "boleh beberapa" (Catatan minuman: less/no ice, less/no sugar, less/no milk);
# - produk menu (consu, PB1 10% di luar harga, deskripsi untuk halaman tamu) dan harganya di daftar harga
#   "Harga Obonk Solo". Harga = harga cetak e-menu, sebelum PB1, sama dengan daftar harga kasir Odoo 12 Solo;
# - kasir POS OBONK SOLO menampilkan harga sebelum pajak seperti e-menu (iface_tax_included = subtotal);
# - menu dan paket UJI diarsipkan (hilang dari kasir); tagihan lama yang memuatnya tidak berubah.
# Butuh pos-uji.py sudah dijalankan (kasir, PB1, daftar harga). Meja tetap seperti pos-uji.py (Lantai 1, meja 1-10):
# jumlah meja Obonk Solo tidak terbaca dari Odoo 12 (akun baca-saja tanpa hak POS).
import json
import re

menu = json.loads(MENU_JSON)  # noqa: F821 (ditempelkan di depan skrip)

# Kasir Obonk Solo ada di perusahaan OBONK SOLO sejak 9 Des 2026 (pindah-kasir-solo.py), bukan POS OBONK SOLO.
solo = env['res.company'].search([('name', '=', 'OBONK SOLO')], limit=1)
assert solo, 'Perusahaan OBONK SOLO belum ada'
root = env.ref('base.main_company')
pb1 = env['account.tax'].with_company(root).search([('name', '=', 'PB1 10%'), ('company_id', '=', root.id)], limit=1)
assert pb1, 'Pajak PB1 10% belum ada (jalankan pos-uji.py dulu)'
pricelist = env['product.pricelist'].search([('name', '=', 'Harga Obonk Solo')], limit=1)
config = env['pos.config'].search([('name', '=', 'POS OBONK SOLO'), ('company_id', '=', solo.id)], limit=1)
assert pricelist and config, 'Kasir POS OBONK SOLO atau daftar harga Harga Obonk Solo belum ada (jalankan pos-uji.py dulu)'

Data = env['ir.model.data']
Tmpl = env['product.template'].with_company(solo)
created = {'kategori': 0, 'menu': 0}


def slug(text):
    return re.sub(r'[^a-z0-9]+', '_', text.lower()).strip('_')


def by_xid(name, model, values):
    """The record behind __import__.koki_menu_solo_<name>, updated with values, or created and given that id."""
    full = f'koki_menu_solo_{name}'
    found = Data.search([('module', '=', '__import__'), ('name', '=', full)], limit=1)
    record = env[model].browse(found.res_id).exists() if found else env[model]
    if record:
        record.write(values)
        return record, False
    record = (Tmpl if model == 'product.template' else env[model]).create(values)
    if found:
        found.res_id = record.id
    else:
        Data.create({'module': '__import__', 'name': full, 'model': model, 'res_id': record.id, 'noupdate': True})
    return record, True


def attribute(name, multi=False):
    a = env['product.attribute'].search([('name', '=', name)], limit=1)
    display = 'multi' if multi else 'radio'
    return a or env['product.attribute'].create({'name': name, 'create_variant': 'no_variant', 'display_type': display})


def attribute_value(attr, name):
    v = attr.value_ids.filtered(lambda x: x.name == name)[:1]
    return v or env['product.attribute.value'].create({'attribute_id': attr.id, 'name': name})


def option(spec):
    spec = menu['options'][spec] if isinstance(spec, str) else spec
    values = [(v, 0) if isinstance(v, str) else (v[0], v[1]) for v in spec['values']]
    attr = attribute(spec['name'], spec.get('multi', False))
    found = [(attribute_value(attr, n), extra) for n, extra in values]
    # Guests see the values in e-menu order (Rare to Well Done), also when an older value came first.
    for i, (value, _) in enumerate(found):
        if value.sequence != i:
            value.sequence = i
    return attr, found


has_public_description = 'public_description' in Tmpl._fields
categories = []
for seq, category in enumerate(menu['categories'], start=1):
    pos_categ, new = by_xid(f"kategori_{slug(category['name'])}", 'pos.category', {'name': category['name'], 'sequence': 100 + seq})
    created['kategori'] += new
    categories.append(pos_categ)

    for item in category['items']:
        options = [option(o) for o in item.get('options', [])]
        values = {
            'name': item['name'], 'type': 'consu', 'sale_ok': True, 'purchase_ok': False, 'available_in_pos': True,
            'list_price': item['price'], 'pos_categ_ids': [(6, 0, [pos_categ.id])], 'taxes_id': [(6, 0, [pb1.id])],
            'description_sale': item.get('description') or False,
        }
        if has_public_description:
            values['public_description'] = item.get('description') or False
        tmpl, new = by_xid(f"menu_{slug(item['name'])}", 'product.template', values)
        created['menu'] += new

        # Attribute lines follow the e-menu: same attributes and values, extras on the values.
        wanted = {attr.id: (attr, vals) for attr, vals in options}
        for line in tmpl.attribute_line_ids:
            if line.attribute_id.id not in wanted:
                line.unlink()
        for attr, vals in wanted.values():
            line = tmpl.attribute_line_ids.filtered(lambda x: x.attribute_id == attr)[:1]
            ids = [v.id for v, _ in vals]
            if line:
                line.value_ids = [(6, 0, ids)]
            else:
                tmpl.write({'attribute_line_ids': [(0, 0, {'attribute_id': attr.id, 'value_ids': [(6, 0, ids)]})]})
        for line_seq, (attr, vals) in enumerate(wanted.values()):
            line = tmpl.attribute_line_ids.filtered(lambda x: x.attribute_id == attr)[:1]
            if 'sequence' in line._fields and line.sequence != line_seq:
                line.sequence = line_seq
            for i, (value, extra) in enumerate(vals):
                ptav = line.product_template_value_ids.filtered(lambda x: x.product_attribute_value_id == value)[:1]
                if not ptav:
                    continue
                if ptav.price_extra != extra:
                    ptav.price_extra = extra
                # The order guests pick from (Rare to Well Done), as in the e-menu.
                if 'sequence' in ptav._fields and ptav.sequence != i:
                    ptav.sequence = i

        rule = pricelist.item_ids.filtered(lambda r: r.applied_on == '1_product' and r.product_tmpl_id == tmpl)[:1]
        if rule:
            rule.write({'compute_price': 'fixed', 'fixed_price': item['price']})
        else:
            pricelist.write({'item_ids': [(0, 0, {'applied_on': '1_product', 'product_tmpl_id': tmpl.id,
                                                   'compute_price': 'fixed', 'fixed_price': item['price']})]})

# The test menu leaves the cashier; the draft menu replaces it. Archived rather than taken out of the cashier,
# because products in a combo must stay available in POS (the UJI combo keeps them).
uji = Tmpl.search([('name', '=like', 'UJI %')])
uji.write({'active': False})
config.write({'iface_tax_included': 'subtotal'})

env['ir.config_parameter'].sudo().set_str('koki.menu_solo', '1')
env.cr.commit()
print('Siap:', len(categories), 'kategori (baru', created['kategori'], ')',
      '| menu', sum(len(c['items']) for c in menu['categories']), '(baru', created['menu'], ')',
      '| UJI diarsipkan', len(uji), '| harga tampil', config.iface_tax_included)
