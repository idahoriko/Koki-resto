# Beri posisi di denah kasir untuk meja yang belum punya (floor_plan_layout kosong), supaya tidak bertumpuk di pojok.
# Meja disusun berurutan nomor dalam grid 5 kolom, di bawah meja yang sudah punya posisi. Aman diulang: meja yang
# sudah berposisi (termasuk yang digeser kasir) tidak diubah.
#
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/susun-meja.py
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < deploy/odoo-staging/susun-meja.py
#
# 8 Des 2026: meja Obonk Solo dari pos-uji.py dan Kelola meja dibuat tanpa posisi; hanya Meja 10 terlihat.
import os
import uuid

KOLOM, LEBAR, TINGGI, JARAK, KIRI, ATAS = 5, 130, 100, 40, 60, 50
JALANKAN = os.environ.get('JALANKAN') == '1'

for floor in env['restaurant.floor'].sudo().search([]):
    tables = floor.table_ids.sorted('table_number')
    loose = tables.filtered(lambda t: not t.floor_plan_layout)
    if not loose:
        continue
    placed = tables - loose
    top = max([(t.floor_plan_layout or {}).get('top', 0) + (t.floor_plan_layout or {}).get('height', 0) for t in placed] or [0])
    start = top + JARAK if placed else ATAS
    for i, table in enumerate(loose):
        table.floor_plan_layout = {
            'top': start + (i // KOLOM) * (TINGGI + JARAK), 'left': KIRI + (i % KOLOM) * (LEBAR + JARAK),
            'width': LEBAR, 'height': TINGGI, 'shape': 'square', 'color': 'green', 'uuid': uuid.uuid4().hex[:16],
        }
    print(floor.name, ':', len(loose), 'meja disusun', [t.table_number for t in loose])

if JALANKAN:
    env.cr.commit()
    print('Tersimpan. Muat ulang layar kasir.')
else:
    env.cr.rollback()
    print('Uji kering: tidak ada yang disimpan. Jalankan lagi dengan JALANKAN=1.')
