# Metode bayar kasir Obonk Solo: Tunai (jurnal kas perusahaan kasir), QRIS, dan Akun Saldo. Aman diulang.
# Kasir pindah ke perusahaan OBONK SOLO 9 Des 2026 (pindah-kasir-solo.py membuat jurnal dan metode yang sama).
#
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/metode-bayar.py
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/metode-bayar.py
#
# - QRIS: jurnal bank "QRIS" (kode QRIS) di perusahaan kasir; uang masuk dicocokkan dengan mutasi rekening QRIS.
#   QRIS statis di meja kasir; QR dinamis dari bank (qr_code_method) belum dipakai.
# - Akun Saldo: metode tanpa jurnal = "Customer Account" (pay_later) Odoo. Kasir wajib memilih pelanggan; nilai
#   tercatat sebagai piutang pelanggan itu, dan isi ulang/pelunasan diterima lewat Tunai/QRIS (Settle Account).
# KASIR (bawaan "POS OBONK SOLO") memilih kasir. Kasir memuat ulang layar setelahnya.
import os

KASIR = os.environ.get('KASIR', 'POS OBONK SOLO')
JALANKAN = os.environ.get('JALANKAN') == '1'

config = env['pos.config'].sudo().search([('name', '=', KASIR)], limit=1)
if not config:
    raise SystemExit(f'Kasir {KASIR} tidak ada.')
company = config.company_id
env = env(context=dict(env.context, allowed_company_ids=[company.id]))
Journal = env['account.journal'].sudo()
Method = env['pos.payment.method'].sudo().with_context(active_test=False)

journal = Journal.search([('code', '=', 'QRIS'), ('company_id', '=', company.id)], limit=1)
if not journal:
    journal = Journal.create({'name': 'QRIS', 'code': 'QRIS', 'type': 'bank', 'company_id': company.id})
    print('jurnal dibuat: QRIS')

# Tunai must use a cash journal of the cashier's own company: with the parent's (PT Koki) the cashier cannot write
# the cash statement and every cash payment fails (Access Error on account.bank.statement, 8 Des 2026). Odoo only
# lets the journal change with no open session of the cashier.
cash = Journal.search([('code', '=', 'TUNAI'), ('company_id', '=', company.id)], limit=1)
if not cash:
    cash = Journal.create({'name': 'Tunai', 'code': 'TUNAI', 'type': 'cash', 'company_id': company.id})
    print('jurnal dibuat: Tunai')

wanted = [('Tunai', cash.id, 'cash'), ('QRIS', journal.id, 'bank'), ('Akun Saldo', False, 'pay_later')]
if config.current_session_id:
    tunai = Method.search([('name', '=', 'Tunai'), ('company_id', '=', company.id)], limit=1)
    if tunai.journal_id != cash:
        raise SystemExit(f'Sesi {config.current_session_id.name} masih terbuka: tutup dulu agar Tunai bisa pindah ke jurnal {company.name}.')
methods = env['pos.payment.method']
for name, journal_id, kind in wanted:
    method = Method.search([('name', '=', name), ('company_id', '=', company.id)], limit=1)
    if not method:
        method = Method.create({'name': name, 'company_id': company.id, 'journal_id': journal_id, 'type': kind})
        print('metode dibuat:', name)
    # Odoo refuses any write to a method in an open session, even an unchanged one: write only what differs.
    changes = {k: v for k, v in {'active': True, 'journal_id': journal_id, 'type': kind}.items()
               if (method[k].id if k == 'journal_id' else method[k]) != v}
    if changes:
        method.write(changes)
    methods |= method

config.write({'payment_method_ids': [(4, m.id) for m in methods]})
print(KASIR, ':', [(m.name, m.type) for m in config.payment_method_ids])

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Muat ulang layar kasir.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
