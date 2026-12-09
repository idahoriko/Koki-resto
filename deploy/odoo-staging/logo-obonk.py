# Obonk logo for the Obonk cashiers in Odoo (receipt, cashier sign-in screen, customer display), instead of the
# Odoo placeholder. Only the companies that sell through an Obonk cashier change: the POS companies ("POS OBONK ..."),
# and OBONK SOLO since its cashier moved there (9 Dec 2026). Other outlet companies keep theirs. Safe to run again.
#
#   scp public/brand/obonk/logo-merah.png root@<vps>:/tmp/logo-obonk.png
#   ssh root@<vps> 'docker cp /tmp/logo-obonk.png koki-odoo:/tmp/logo-obonk.png'
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/logo-obonk.py
#
# The cashier (POS) picks the company logo up on its next reload. A cashier set to "Customise info" with its own
# logo keeps that one.
import base64

with open('/tmp/logo-obonk.png', 'rb') as f:
    raw = f.read()
try:  # Odoo 20 takes file content as a BinaryValue
    from odoo.tools.binary import BinaryBytes

    logo = BinaryBytes(raw, 'logo-obonk.png')
except ImportError:  # older Odoo takes base64
    logo = base64.b64encode(raw)

# The companies of the Obonk restaurant cashiers: Obonk Solo's moved from POS OBONK SOLO to OBONK SOLO on 9 Dec 2026.
companies = env['pos.config'].sudo().search([('name', '=ilike', 'POS OBONK%'), ('module_pos_restaurant', '=', True)]).company_id \
    | env['res.company'].sudo().search([('name', '=ilike', 'POS OBONK%'), ('name', 'not ilike', '(tidak dipakai)')])
if not companies:
    raise SystemExit('Tidak ada perusahaan kasir Obonk.')

for company in companies:
    company.logo = logo
    print('logo Obonk:', company.name)

for config in env['pos.config'].sudo().search([('company_id', 'in', companies.ids)]):
    source = 'logo sendiri (Customise info)' if config.use_custom_receipt_info and config.custom_logo else 'logo perusahaan'
    print('kasir:', config.name, '->', source, '| logo struk terisi:', bool(config.logo))

env.cr.commit()
