# Fondasi akuntansi bersama PT Koki di Odoo 20 produksi, dipakai semua cabang. Wajib sebelum kasir outlet mana pun
# pindah ke Odoo 20 (Obonk Solo: 1 Januari 2027). Aman diulang; tanpa JALANKAN=1 hanya uji kering.
#
#   ssh root@<server> 'docker exec -i koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/akuntansi.py
#   ssh root@<server> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki --no-http' < deploy/produksi/odoo/akuntansi.py
#
# - Akun Hutang PB1 (kewajiban lancar; kode AKUN_PB1, bawaan 21230010, nama NAMA_PB1) di baris pajak setiap pajak
#   penjualan "PB1 ..." bertarif > 0 (faktur dan refund). Tanpa akun, Odoo membukukan PB1 ke Penjualan (temuan
#   staging 9 Des 2026). Satu akun untuk semua cabang: setiap baris jurnal kasir membawa cabangnya, jadi PB1 terutang
#   per outlet (= per pemda tempat setor) dibaca dari akun ini per cabang. Kode dan nama boleh diganti finance kapan
#   saja di Odoo; jalankan lagi skrip ini dengan kode baru hanya bila akunnya belum ada.
# - Grup pajak "PB1": struk dan layar kasir menulis "PB1", bukan nama grup bawaan Odoo.
#
# Penilaian persediaan cabang (perpetual AVCO), akun Beban Waste Bahan dan Selisih Hitung Stok, serta akun lokasi
# Scrap dan Inventory adjustment diatur per cabang oleh deploy/odoo-staging/penilaian-perpetual.py.
# Cek keseluruhan per outlet: deploy/produksi/odoo/cek-kesiapan.py.
import os

JALANKAN = os.environ.get('JALANKAN') == '1'
KODE_PB1 = os.environ.get('AKUN_PB1', '21230010')
NAMA_PB1 = os.environ.get('NAMA_PB1', 'Hutang PB1')

root = env.ref('base.main_company')
env = env(context=dict(env.context, allowed_company_ids=[root.id]))
A = env['account.account'].sudo().with_company(root)

payable = A.search([('name', '=', NAMA_PB1)], limit=1) or A.search([('code', '=', KODE_PB1)], limit=1)
if not payable:
    payable = A.create({'code': KODE_PB1, 'name': NAMA_PB1, 'account_type': 'liability_current'})
    print('akun dibuat:', KODE_PB1, NAMA_PB1)
elif payable.account_type != 'liability_current':
    raise SystemExit(f'Akun {payable.code} {payable.name} bertipe {payable.account_type}, bukan kewajiban lancar.')
print('akun PB1:', payable.code, payable.name)

Group = env['account.tax.group'].sudo()
group = Group.search([('name', '=', 'PB1'), ('company_id', '=', root.id)], limit=1)
if not group:
    group = Group.create({'name': 'PB1', 'company_id': root.id})
    print('grup pajak dibuat: PB1')

Tax = env['account.tax'].sudo().with_context(active_test=False)
taxes = Tax.search([('type_tax_use', '=', 'sale'), ('name', '=ilike', 'PB1%'), ('amount', '>', 0),
                    ('company_id', '=', root.id)])
if not taxes:
    raise SystemExit('Pajak PB1 belum ada: jalankan kasir-outlet.py dulu.')
for tax in taxes:
    lines = tax.repartition_line_ids.filtered(lambda l: l.repartition_type == 'tax')
    before = sorted({l.account_id.code or '-' for l in lines})
    lines.filtered(lambda l: l.account_id != payable).write({'account_id': payable.id})
    if tax.tax_group_id != group:
        print(' ', tax.name, ': grup pajak', tax.tax_group_id.name, '-> PB1')
        tax.tax_group_id = group
    print(' ', tax.name, '|', tax.amount, '%', tax.price_include_override or '-', '| aktif', tax.active,
          '| akun baris pajak', before, '->', sorted({l.account_id.code for l in lines}))

if JALANKAN:
    env.cr.commit()
    print('Tersimpan.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
