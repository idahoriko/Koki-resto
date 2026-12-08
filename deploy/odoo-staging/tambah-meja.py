# Lengkapi meja kasir restoran sampai JUMLAH (nomor 1..JUMLAH) di lantai pertama kasir. Meja yang diarsipkan dengan
# nomor itu diaktifkan lagi; meja yang sudah ada tidak diubah. Aman diulang. Sesudahnya jalankan susun-meja.py (posisi
# di denah) dan sinkron menu aplikasi (kode QR meja baru).
#
#   ssh root@<vps> 'docker exec -i -e JUMLAH=45 koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/tambah-meja.py
#   ssh root@<vps> 'docker exec -i -e JUMLAH=45 -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/tambah-meja.py
#
# KASIR (bawaan "POS OBONK SOLO") memilih kasir; KURSI (bawaan 4) kursi meja baru.
# 8 Des 2026: Obonk Solo punya 45 meja (staging sebelumnya 10 dari pos-uji.py).
import os

KASIR = os.environ.get('KASIR', 'POS OBONK SOLO')
JUMLAH = int(os.environ.get('JUMLAH', '0'))
KURSI = int(os.environ.get('KURSI', '4'))
JALANKAN = os.environ.get('JALANKAN') == '1'
if JUMLAH < 1:
    raise SystemExit('Isi JUMLAH, mis. -e JUMLAH=45.')

config = env['pos.config'].sudo().search([('name', '=', KASIR)], limit=1)
if not config or not config.floor_ids:
    raise SystemExit(f'Kasir {KASIR} atau lantainya tidak ada.')
floor = config.floor_ids.sorted('sequence')[:1]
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

active = Table.search_count([('floor_id', '=', floor.id), ('active', '=', True)])
print(f'{KASIR} / {floor.name}: dibuat {len(added)} {added}, diaktifkan lagi {revived}, meja aktif sekarang {active}')

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Jalankan susun-meja.py, lalu sinkron menu di aplikasi.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
