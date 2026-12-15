# User integrasi aplikasi KOKI Resto di Odoo 20 (bukan orang, tanpa password) dengan hak yang sama seperti di staging,
# dan API key-nya. Aman diulang; tanpa JALANKAN=1 hanya uji kering.
#
#   ssh root@<server> 'docker exec -i koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/user-integrasi.py
#   ssh root@<server> 'docker exec -i -e JALANKAN=1 -e BUAT_KEY=1 koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/user-integrasi.py
#
# Jalankan setelah perusahaan.py (user diberi akses ke semua perusahaan yang ada saat itu; ulangi tanpa BUAT_KEY bila
# perusahaan bertambah).
# BUAT_KEY=1 membuat API key baru dan menampilkannya SEKALI: salin ke ODOO_API_KEY di /opt/koki-resto/.env pada
# server, lalu `docker compose up -d --force-recreate` di folder aplikasi. Key berlaku HARI hari (bawaan 90); catat
# tanggal habisnya. Untuk rotasi, jalankan lagi dengan BUAT_KEY=1; key lama tetap berlaku sampai habis atau dihapus di
# Odoo (Pengaturan > Pengguna > integrasi > API Keys).
#
# Hak (sama dengan staging, 8 Des 2026): Inventory / Administrator, Purchase / User, Point of Sale / Administrator
# (meja), Products / Create (menu, daftar harga, pilihan). Key ini bisa mengubah produk: simpan hanya di server.
import datetime
import os

JALANKAN = os.environ.get('JALANKAN') == '1'
BUAT_KEY = os.environ.get('BUAT_KEY') == '1'
HARI = int(os.environ.get('HARI', '90'))
LOGIN = 'integrasi-koki-resto'
GROUPS = ['base.group_multi_company', 'stock.group_stock_manager', 'purchase.group_purchase_user',
          'point_of_sale.group_pos_manager', 'product.group_product_manager']

Users = env['res.users'].sudo().with_context(active_test=False, no_reset_password=True)
companies = env['res.company'].sudo().search([])
user = Users.search([('login', '=', LOGIN)], limit=1)
if not user:
    # Created with the default rights of an internal user first; the groups below are added on top.
    user = Users.create({'name': 'Integrasi KOKI Resto', 'login': LOGIN, 'company_id': env.ref('base.main_company').id,
                         'company_ids': [(6, 0, companies.ids)]})
    print('user dibuat:', LOGIN)
user.write({'active': True, 'company_ids': [(6, 0, companies.ids)], 'group_ids': [(4, env.ref(g).id) for g in GROUPS]})
print(LOGIN, '#', user.id, '| perusahaan', len(user.company_ids), '| grup', ', '.join(sorted(user.group_ids.mapped('full_name'))))

key = None
if BUAT_KEY:
    expires = datetime.datetime.now() + datetime.timedelta(days=HARI)
    # In the user's name; sudo because odoo shell is not a signed-in session of that user.
    key = env['res.users.apikeys'].with_user(user).sudo()._generate('rpc', 'KOKI Resto', expires)
    print('API key dibuat, berlaku sampai', expires.date())

if JALANKAN:
    env.cr.commit()
    if key:
        print('ODOO_API_KEY=' + key)
        print('Salin baris di atas ke /opt/koki-resto/.env sekarang; key tidak ditampilkan lagi.')
    print('Tersimpan.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan' + (' (key tidak jadi dibuat)' if key else '') + '. Jalankan lagi dengan JALANKAN=1.')
