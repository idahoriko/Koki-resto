{
    'name': 'KOKI Resto Bridge',
    'summary': 'Tampilan kasir Obonk (warna, huruf, tombol besar) untuk kasir Obonk',
    'description': """
Modul kecil PT Koki di atas Odoo standar. Tampilan layar kasir POS untuk perusahaan "OBONK ..." atau "POS OBONK ...":
warna e-menu Obonk, huruf League Spartan, logo Obonk di header, dan tombol lebih besar untuk tablet.
Kasir lain (Bebek H. Slamet) tetap tampilan bawaan. Warna meja dari status pesanan QR KOKI Resto bila
parameter sistem resto_bridge.status_url.<id kasir> diisi. Alur kasir, pembayaran, pajak, dan jurnal tidak diubah.
""",
    'version': '20.0.1.1.1',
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
