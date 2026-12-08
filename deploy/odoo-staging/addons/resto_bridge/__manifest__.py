{
    'name': 'KOKI Resto Bridge',
    'summary': 'Tampilan kasir Obonk (warna, huruf, tombol besar) untuk kasir POS OBONK',
    'description': """
Modul kecil PT Koki di atas Odoo standar. Saat ini hanya tampilan layar kasir POS untuk perusahaan "POS OBONK ...":
warna e-menu Obonk, huruf League Spartan, logo Obonk di header, dan tombol lebih besar untuk tablet.
Alur kasir, pembayaran, pajak, dan jurnal tidak diubah. Kasir lain (Bebek H. Slamet) tetap tampilan bawaan.
""",
    'version': '20.0.1.0.0',
    'category': 'Sales/Point of Sale',
    'author': 'PT Koki',
    'license': 'LGPL-3',
    'depends': ['point_of_sale'],
    'assets': {
        'point_of_sale._assets_pos': [
            'resto_bridge/static/src/pos/**/*',
        ],
    },
    'installable': True,
}
