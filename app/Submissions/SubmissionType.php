<?php

namespace App\Submissions;

enum SubmissionType: string
{
    case Receipt = 'receipt';           // terima barang -> stock.picking
    case StockCount = 'stock_count';    // hitung stok -> stock.quant (diterapkan setelah disetujui)
    case Waste = 'waste';               // catat waste -> stock.scrap
    case PurchaseRequest = 'purchase_request'; // minta barang -> purchase.order (RFQ draft)
    case TableBill = 'table_bill';      // menu diantar ke meja (Siap saji) -> baris tagihan meja (pos.order draft) di kasir Odoo
    case TableBillVoid = 'table_bill_void'; // batal di kasir dengan PIN manager -> hapus/kurangi baris tagihan meja + catatan
    case TableMove = 'table_move';      // tamu pindah meja -> tagihan meja (pos.order draft) dipindah ke meja baru
    case TableChange = 'table_change';  // kepala outlet menambah/mengubah/menonaktifkan meja -> restaurant.table di denah kasir
    case MenuChange = 'menu_change';    // kepala outlet menambah/mengubah/menghapus menu -> product.template + daftar harga kasir
    case OptionChange = 'option_change'; // back office mengubah daftar pilihan bersama -> product.attribute (tanpa varian) + nilainya
}
