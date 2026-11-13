<?php

namespace App\Odoo\Legacy;

/**
 * Master data to carry from Odoo 12 to Odoo 20. Transactions and accounting history stay in Odoo 12;
 * stock levels are exported only as the opening balance for the switch-over.
 * Field names are Odoo 12's (e.g. res.partner.supplier, product.supplierinfo.name = the supplier).
 *
 * Obonk runs one company per outlet under PT KOKI. Odoo 12 only shows the read-only user's current company
 * and its children, so that user's current company should be PT KOKI; company_id splits the rows per outlet.
 * BoMs are not exported: Obonk does not use them in Odoo 12 (recipes for Odoo 20 come from elsewhere).
 */
class Odoo12Datasets
{
    /** @return array<string, array{model: string, domain: array, fields: list<string>, archived: bool, group: string}> */
    public static function all(): array
    {
        return [
            'perusahaan' => ['model' => 'res.company', 'domain' => [], 'archived' => false, 'group' => '-',
                'fields' => ['name', 'parent_id']],
            'satuan' => ['model' => 'uom.uom', 'domain' => [], 'archived' => true, 'group' => '-',
                'fields' => ['name', 'category_id', 'uom_type', 'factor', 'rounding', 'active']],
            'kategori' => ['model' => 'product.category', 'domain' => [], 'archived' => false, 'group' => '-',
                'fields' => ['name', 'complete_name', 'parent_id']],
            'produk' => ['model' => 'product.product', 'domain' => [], 'archived' => true, 'group' => '-',
                'fields' => ['company_id', 'default_code', 'name', 'type', 'categ_id', 'uom_id', 'uom_po_id', 'standard_price', 'list_price',
                    'barcode', 'sale_ok', 'purchase_ok', 'available_in_pos', 'product_tmpl_id', 'active']],
            'supplier' => ['model' => 'res.partner', 'domain' => [['supplier', '=', true]], 'archived' => true, 'group' => '-',
                'fields' => ['company_id', 'name', 'ref', 'phone', 'mobile', 'email', 'vat', 'street', 'city', 'active']],
            'harga_supplier' => ['model' => 'product.supplierinfo', 'domain' => [], 'archived' => false, 'group' => 'Purchase: User',
                'fields' => ['company_id', 'name', 'product_tmpl_id', 'product_id', 'product_code', 'price', 'min_qty', 'delay', 'currency_id']],
            'gudang' => ['model' => 'stock.warehouse', 'domain' => [], 'archived' => true, 'group' => 'Inventory: User',
                'fields' => ['company_id', 'name', 'code', 'lot_stock_id', 'active']],
            'lokasi' => ['model' => 'stock.location', 'domain' => [], 'archived' => true, 'group' => 'Inventory: User',
                'fields' => ['company_id', 'complete_name', 'name', 'usage', 'location_id', 'scrap_location', 'active']],
            'stok' => ['model' => 'stock.quant', 'domain' => [['location_id.usage', '=', 'internal']], 'archived' => false, 'group' => 'Inventory: User',
                'fields' => ['company_id', 'product_id', 'location_id', 'quantity', 'reserved_quantity']],
            'outlet_pos' => ['model' => 'pos.config', 'domain' => [], 'archived' => true, 'group' => 'Point of Sale: User',
                'fields' => ['company_id', 'name', 'stock_location_id', 'picking_type_id', 'active']],
        ];
    }
}
