<?php

namespace App\Submissions;

enum SubmissionType: string
{
    case Receipt = 'receipt';           // terima barang -> stock.picking
    case StockCount = 'stock_count';    // hitung stok -> stock.quant (diterapkan setelah disetujui)
    case Waste = 'waste';               // catat waste -> stock.scrap
    case PurchaseRequest = 'purchase_request'; // minta barang -> purchase.order (RFQ draft)
}
