# Persediaan perpetual dengan biaya rata-rata (AVCO) untuk cabang outlet (keputusan 9 Des 2026). Aman diulang.
#
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/penilaian-perpetual.py
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/penilaian-perpetual.py
#
# Tanpa JALANKAN=1 hanya uji kering. PERUSAHAAN (bawaan OBONK SOLO) memilih cabang.
# SALDO_AWAL=1 untuk hitung stok awal (31 Desember): lokasi Inventory adjustment memakai akun saldo awal (ekuitas,
# AKUN_SALDO_AWAL, bawaan 39000000 Historical Balance; dikonfirmasi finance), supaya stok awal tidak tercatat sebagai
# pendapatan. Sesudah hitung awal disetujui, jalankan lagi tanpa SALDO_AWAL.
#
# Odoo 20 menamainya "Perpetual (at invoicing)", berbeda dari Odoo <=18:
# - terima barang belum dijurnal; biaya rata-rata diperbarui dari harga PO;
# - tagihan supplier: Persediaan / Hutang usaha (biaya rata-rata dikoreksi ke harga tagihan);
# - waste dan hitung stok dijurnal saat divalidasi, hanya bila lokasi lawannya punya akun;
# - tutup sesi kasir: HPP / Persediaan untuk bahan yang terpakai (butuh resep, BoM kit).
#
# Yang diatur:
# - cabang: penilaian perpetual + biaya rata-rata sebagai bawaan semua kategori produknya. Kategori yang punya
#   pengaturan sendiri untuk cabang ini tidak diubah, hanya dilaporkan;
# - akun bersama PT Koki (dipakai semua cabang), tipe Cost of Revenue: 51000020 Beban Waste Bahan dan
#   51000030 Selisih Hitung Stok, sehingga laba kotor = penjualan - HPP - waste - selisih hitung;
# - lokasi Scrap cabang -> Beban Waste Bahan; lokasi Inventory adjustment -> Selisih Hitung Stok.
import os

JALANKAN = os.environ.get('JALANKAN') == '1'
SALDO_AWAL = os.environ.get('SALDO_AWAL') == '1'
NAMA = os.environ.get('PERUSAHAAN', 'OBONK SOLO')
KODE_SALDO_AWAL = os.environ.get('AKUN_SALDO_AWAL', '39000000')

root = env.ref('base.main_company')
co = env['res.company'].sudo().search([('name', '=', NAMA)], limit=1)
if not co:
    raise SystemExit(f'Perusahaan {NAMA} tidak ada.')
env = env(context=dict(env.context, allowed_company_ids=[co.id, root.id]))
A = env['account.account'].sudo().with_company(root)


def account(code, name=None, kind=None):
    found = A.search([('code', '=', code)], limit=1)
    if not found:
        if not name:
            raise SystemExit(f'Akun {code} tidak ada di bagan akun PT Koki.')
        found = A.create({'code': code, 'name': name, 'account_type': kind})
        print('akun dibuat:', code, name)
    return found


waste = account('51000020', 'Beban Waste Bahan', 'expense_direct_cost')
difference = account('51000030', 'Selisih Hitung Stok', 'expense_direct_cost')
opening = account(KODE_SALDO_AWAL) if SALDO_AWAL else None

company = co.with_company(co)
before = (company.inventory_valuation, company.cost_method)
if before != ('real_time', 'average'):
    company.write({'inventory_valuation': 'real_time', 'cost_method': 'average'})
print(NAMA, ': penilaian', before, '->', (company.inventory_valuation, company.cost_method),
      '| akun persediaan', company.account_stock_valuation_id.code, company.account_stock_valuation_id.name,
      '| jurnal stok', company.account_stock_journal_id.code, '| anglo-saxon', company.anglo_saxon_accounting)
if not company.account_stock_valuation_id or not company.account_stock_journal_id:
    raise SystemExit('Akun persediaan atau jurnal stok cabang belum ada.')

Product = env['product.template'].sudo().with_company(co)
for cat in env['product.category'].sudo().with_company(co).search([]):
    storable = Product.search_count([('categ_id', '=', cat.id), ('is_storable', '=', True)])
    if storable and (cat.property_valuation, cat.property_cost_method) != ('real_time', 'average'):
        print('  kategori dengan pengaturan sendiri (tidak diubah):', cat.complete_name, cat.property_valuation, cat.property_cost_method,
              '|', storable, 'bahan')
    elif storable and (cat.property_account_expense_categ_id.account_type != 'expense_direct_cost'
                       or cat.property_stock_valuation_account_id != company.account_stock_valuation_id):
        print('  periksa akun kategori:', cat.complete_name, '| beban', cat.property_account_expense_categ_id.code,
              '| persediaan', cat.property_stock_valuation_account_id.code)

L = env['stock.location'].sudo()
for name, target in [('Scrap', waste), ('Inventory adjustment', opening or difference)]:
    location = L.search([('company_id', '=', co.id), ('usage', '=', 'inventory'), ('name', '=', name)], limit=1)
    if not location:
        raise SystemExit(f'Lokasi {name} {NAMA} tidak ada.')
    if location.valuation_account_id != target:
        print('lokasi', location.complete_name, ':', location.valuation_account_id.code or '-', '->', target.code, target.name)
        location.valuation_account_id = target
    else:
        print('lokasi', location.complete_name, ':', target.code, target.name, '(sudah)')

storable = Product.search([('is_storable', '=', True)])
print('bahan distok:', len(storable), '| semua perpetual AVCO:',
      all(p.valuation == 'real_time' and p.cost_method == 'average' for p in storable.product_variant_ids))

if JALANKAN:
    env.cr.commit()
    print('Tersimpan.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
