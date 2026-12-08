# Gabungkan isi pilihan yang ganda dalam satu kelompok (atribut tanpa varian) menjadi satu nama. Aplikasi belum bisa
# menggabungkan atau menghapus isi daftar pilihan, jadi ini dijalankan lewat odoo shell. Aman diulang.
#
#   cd deploy/odoo-staging
#   ssh root@<vps> 'docker exec -i koki-odoo odoo shell -d koki_staging --no-http' < gabung-pilihan.py
#
# Tanpa JALANKAN=1 hanya menampilkan rencana (uji kering, semua dibatalkan). Untuk menulis:
#   ssh root@<vps> 'docker exec -i -e JALANKAN=1 koki-odoo odoo shell -d koki_staging --no-http' < gabung-pilihan.py
#
# Cara kerja per baris GABUNG (kelompok, nama akhir, nama lain):
# - Isi yang dipakai paling banyak menu aktif disimpan dan diberi nama akhir. Id pilihan di menu, keranjang tamu, dan
#   pesanan tidak berubah.
# - Isi lain dilepas dari setiap menu aktif, dan isi yang disimpan dipasang bila belum ada; harga tambahan dan urutan
#   ikut. Isi lain lalu diberi akhiran " (ganda)" (supaya pencarian lewat nama, mis. OptionLibraryWriter, tidak
#   mengaktifkannya lagi) dan diarsipkan.
# - Menu yang diarsipkan tidak diubah. Melepas isi dari menu membuat Odoo menghapus pilihan itu (PTAV), juga dari baris
#   penjualan lama; nama baris di struk tetap. Menu arsip dibiarkan agar riwayat penjualannya utuh.
# Sesudahnya jalankan sinkron menu aplikasi (tombol "Sinkron dari Odoo" atau php artisan odoo:sinkron-menu).
#
# 8 Des 2026: Saus di staging ganda, BBQ/Black Pepper dari pos-uji.py dan Barbeque/Blackpepper dari draf e-menu.
# Nama akhir dipilih BBQ (nama di kasir Odoo 12) dan Black Pepper. Draf menu JSON ikut diubah.
import os

GABUNG = [
    ('Saus', 'BBQ', ['Barbeque', 'Barbecue']),
    ('Saus', 'Black Pepper', ['Blackpepper']),
]

JALANKAN = os.environ.get('JALANKAN') == '1'
PAV = env['product.attribute.value'].with_context(active_test=False)
PTAV = env['product.template.attribute.value'].with_context(active_test=False)
LINE = env['product.template.attribute.line'].with_context(active_test=False)


def active_dishes(value):
    lines = LINE.search([('value_ids', 'in', value.ids), ('active', '=', True)])
    return lines.filtered(lambda l: l.product_tmpl_id.with_context(active_test=False).active)


for group, final, others in GABUNG:
    attr = env['product.attribute'].search([('name', '=', group), ('create_variant', '=', 'no_variant')], limit=1)
    if not attr:
        print(f'{group}: kelompok tidak ada, dilewati')
        continue
    found = PAV.search([('attribute_id', '=', attr.id), ('name', 'in', [final] + others)])
    if not found:
        print(f'{group} / {final}: tidak ada isi dengan nama itu, dilewati')
        continue
    keep = max(found, key=lambda v: (v.active, len(active_dishes(v)), v.name == final, -v.id))
    print(f'{group} / {final}: simpan isi {keep.id} {keep.name!r} ({len(active_dishes(keep))} menu aktif)')

    for dup in found - keep:
        lines = active_dishes(dup)
        archived = LINE.search([('value_ids', 'in', dup.ids), ('active', '=', True)]) - lines
        print(f'  gabungkan isi {dup.id} {dup.name!r}: {len(lines)} menu aktif, {len(archived)} menu arsip dibiarkan')
        for line in lines:
            old = PTAV.search([('attribute_line_id', '=', line.id), ('product_attribute_value_id', '=', dup.id)], limit=1)
            extra, sequence = old.price_extra, old.sequence
            had = keep in line.value_ids
            line.write({'value_ids': [(3, dup.id)] + ([] if had else [(4, keep.id)])})
            if not had:
                PTAV.search([('attribute_line_id', '=', line.id), ('product_attribute_value_id', '=', keep.id),
                             ('ptav_active', '=', True)], limit=1).write({'price_extra': extra, 'sequence': sequence})
            note = 'sudah punya isi yang disimpan' if had else f'pindah, tambahan {extra:g}'
            print(f'    {line.product_tmpl_id.name}: {note}')
        dup.write({'name': f'{dup.name} (ganda)', 'active': False})
        print(f'    isi {dup.id} menjadi {dup.name!r}, diarsipkan')

    if keep.name != final:
        print(f'  ganti nama isi {keep.id}: {keep.name!r} -> {final!r}')
        keep.name = final
    if not keep.active:
        keep.active = True

print('\nSaus sekarang:', [(v.id, v.name, v.sequence) for v in env['product.attribute'].search([('name', '=', 'Saus')]).value_ids])
if JALANKAN:
    env.cr.commit()
    print('DITULIS')
else:
    env.cr.rollback()
    print('UJI KERING: tidak ada yang ditulis (JALANKAN=1 untuk menulis)')
