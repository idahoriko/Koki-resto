# Struktur perusahaan Odoo 20 produksi: tujuh outlet sebagai cabang PT Koki, masing-masing dengan gudang berkode
# Odoo 12 dan bagan akun Indonesia. Aman diulang; tanpa JALANKAN=1 hanya uji kering.
#
#   ssh root@<server> 'docker exec -i koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/perusahaan.py
#   ssh root@<server> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/perusahaan.py
#
# Satu perusahaan per outlet (keputusan 9 Des 2026 untuk Obonk Solo): stok, pembelian, dan kasir outlet ada di
# perusahaan yang sama. Perusahaan "POS ..." dari pola Odoo 12 tidak dibuat; bila finance memutuskan outlet lain tetap
# memakainya, tambahkan perusahaannya lalu jalankan php artisan odoo:sinkron-outlet. Nama harus sama dengan outlet
# aplikasi (huruf besar/kecil dan tanda baca diabaikan), karena odoo:sinkron-outlet mencocokkan lewat nama.
# Tanpa data uji: produk dan supplier datang dari impor data induk.
import os

JALANKAN = os.environ.get('JALANKAN') == '1'
OUTLET = [
    ('OBONK SOLO', 'OSOLO'), ('OBONK BALI', 'OBALI'), ('OBONK BUARAN', 'OBUAR'), ('OBONK JATIWARINGIN', 'OJATI'),
    ('BEBEK H.SLAMET JATIWARINGIN', 'BJATI'), ('BEBEK H.SLAMET BUARAN', 'BBUAR'), ('BEBEK H.SLAMET KARTINI', 'BKART'),
]

C = env['res.company'].sudo()
root = env.ref('base.main_company')
if not root.chart_template:
    raise SystemExit('PT Koki belum punya bagan akun: tunggu koki-odoo-modul selesai (docker compose ps -a).')

for name, code in OUTLET:
    company = C.search([('name', '=', name)], limit=1)
    made = not company
    if made:
        company = C.create({'name': name, 'parent_id': root.id, 'country_id': root.country_id.id, 'currency_id': root.currency_id.id})
    # Odoo 20 does not make a warehouse for a new company by itself.
    W = env['stock.warehouse'].sudo().with_company(company)
    warehouse = W.search([('company_id', '=', company.id)], limit=1)
    if not warehouse:
        warehouse = W.create({'name': name, 'code': code, 'company_id': company.id})
    if not company.chart_template:
        env['account.chart.template'].try_loading('id', company)
    scrap = env['stock.location'].sudo().search([('company_id', '=', company.id), ('usage', '=', 'inventory'), ('name', '=', 'Scrap')], limit=1)
    print(name, '#', company.id, '(dibuat)' if made else '(sudah ada)', '| gudang', warehouse.code,
          '| lokasi Scrap', 'ada' if scrap else 'TIDAK ADA', '| bagan akun', company.chart_template or '-')

# Every internal user works across the branches, as in Odoo 12.
companies = C.search([])
multi = env.ref('base.group_multi_company')
for user in env['res.users'].sudo().search([('share', '=', False)]):
    user.write({'company_ids': [(6, 0, companies.ids)], 'group_ids': [(4, multi.id)]})
print('Perusahaan:', len(companies), '|', ', '.join(companies.mapped('name')))

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Berikutnya: user-integrasi.py, lalu kasir-outlet.py per outlet.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
