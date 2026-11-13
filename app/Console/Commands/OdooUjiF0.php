<?php

namespace App\Console\Commands;

use App\Odoo\OdooGateway;
use Illuminate\Console\Command;
use Throwable;

/**
 * F0 acceptance check: runs the four core calls (receipt, scrap, stock count, RFQ) against the configured
 * Odoo through OdooGateway, using clearly labelled test data. Meant for the staging database only.
 */
class OdooUjiF0 extends Command
{
    protected $signature = 'odoo:uji-f0 {--yakin : Jalankan tanpa konfirmasi}';

    protected $description = 'Uji empat panggilan inti F0 (terima barang, scrap, opname, RFQ) ke Odoo staging';

    private OdooGateway $odoo;

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    public function handle(OdooGateway $odoo): int
    {
        if (config('odoo.driver') === 'fake') {
            $this->error('ODOO_DRIVER masih "fake". Set ODOO_DRIVER=json2 beserta ODOO_URL, ODOO_DATABASE, ODOO_API_KEY.');

            return self::FAILURE;
        }

        $target = config('odoo.url').' / '.config('odoo.database');
        if (! $this->option('yakin') && ! $this->confirm("Ini membuat dokumen uji (terima barang, scrap, opname, RFQ) untuk produk \"UJI F0\" di {$target}. Lanjut?")) {
            return self::FAILURE;
        }

        $this->odoo = $odoo;
        $tag = 'UJI-F0:'.now()->format('YmdHis');

        try {
            $ctx = $this->prepare();
        } catch (Throwable $e) {
            $this->error('Persiapan data uji gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->step('1. Terima barang (stock.picking)', fn () => $this->receipt($ctx, $tag));
        $this->step('2. Scrap / waste (stock.move action_scrap)', fn () => $this->scrap($ctx, $tag));
        $this->step('3. Hitung stok (stock.quant)', fn () => $this->count($ctx));
        $this->step('4. Minta barang (purchase.order RFQ)', fn () => $this->rfq($ctx, $tag));

        $this->table(['Panggilan', 'Hasil', 'Keterangan'], $this->rows);

        $failed = collect($this->rows)->where(1, 'GAGAL')->count();
        $failed ? $this->error("{$failed} dari 4 panggilan gagal.") : $this->info('Keempat panggilan inti berhasil. Syarat selesai F0 terpenuhi untuk database ini.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function prepare(): array
    {
        $kg = $this->odoo->searchRead('uom.uom', [['name', '=', 'kg']], ['id'], 1)[0]['id']
            ?? throw new \RuntimeException('Satuan "kg" tidak ditemukan di Odoo.');

        // Master data is created on the Odoo side (deploy service koki-odoo-datauji): the integration user
        // deliberately has no right to create products or partners.
        $product = $this->odoo->searchRead('product.product', [['name', '=', 'UJI F0 Tenderloin']], ['id'], 1)[0]['id']
            ?? throw new \RuntimeException('Produk "UJI F0 Tenderloin" belum ada di Odoo. Deploy ulang project koki-odoo (layanan koki-odoo-datauji).');

        $supplier = $this->odoo->searchRead('res.partner', [['name', '=', 'UJI F0 Supplier']], ['id'], 1)[0]['id']
            ?? throw new \RuntimeException('Supplier "UJI F0 Supplier" belum ada di Odoo. Deploy ulang project koki-odoo (layanan koki-odoo-datauji).');

        $wh = $this->odoo->searchRead('stock.warehouse', [], ['lot_stock_id', 'in_type_id'], 1)[0]
            ?? throw new \RuntimeException('Belum ada gudang (stock.warehouse) di Odoo.');
        $company = $this->odoo->searchRead('res.company', [], ['scrap_location_id'], 1)[0];

        return [
            'kg' => $kg,
            'product' => $product,
            'supplier' => $supplier,
            'stock' => $wh['lot_stock_id'][0],
            'in_type' => $wh['in_type_id'][0],
            'scrap' => $company['scrap_location_id'][0] ?? throw new \RuntimeException('Perusahaan belum punya lokasi scrap.'),
        ];
    }

    private function receipt(array $c, string $tag): string
    {
        $before = $this->qty($c);
        $picking = $this->odoo->create('stock.picking', [
            'picking_type_id' => $c['in_type'], 'partner_id' => $c['supplier'], 'origin' => $tag,
            'move_ids' => [[0, 0, ['product_id' => $c['product'], 'product_uom_qty' => 5, 'uom_id' => $c['kg']]]],
        ]);
        $this->odoo->call('stock.picking', 'action_confirm', [$picking]);
        $moves = array_column($this->odoo->searchRead('stock.move', [['picking_id', '=', $picking]], ['id']), 'id');
        $this->odoo->call('stock.move', 'write', $moves, ['vals' => ['quantity' => 5, 'picked' => true]]);
        $result = $this->odoo->call('stock.picking', 'button_validate', [$picking]);

        $row = $this->odoo->call('stock.picking', 'read', [$picking], ['fields' => ['name', 'state']])[0];
        $this->expect($row['state'] === 'done', "status {$row['state']}, jawaban validasi: ".json_encode($result));

        return "{$row['name']} selesai, stok {$before} → {$this->qty($c)} kg";
    }

    private function scrap(array $c, string $tag): string
    {
        $before = $this->qty($c);
        $move = $this->odoo->create('stock.move', [
            'product_id' => $c['product'], 'product_uom_qty' => 1, 'quantity' => 1, 'uom_id' => $c['kg'],
            'location_id' => $c['stock'], 'location_dest_id' => $c['scrap'], 'origin' => $tag,
        ]);
        $result = $this->odoo->call('stock.move', 'action_scrap', [$move]);

        $row = $this->odoo->call('stock.move', 'read', [$move], ['fields' => ['reference', 'state', 'is_scrap']])[0];
        $this->expect($row['state'] === 'done' && $row['is_scrap'], "status {$row['state']}, jawaban: ".json_encode($result));

        return "{$row['reference']} selesai, stok {$before} → {$this->qty($c)} kg";
    }

    private function count(array $c): string
    {
        $ids = $this->odoo->call('stock.quant', 'create', [], [
            'vals_list' => [['product_id' => $c['product'], 'location_id' => $c['stock'], 'inventory_quantity' => 3.5]],
            'context' => ['inventory_mode' => true],
        ]);
        $this->odoo->call('stock.quant', 'action_apply_inventory', (array) $ids);

        $after = $this->qty($c);
        $this->expect(abs($after - 3.5) < 0.001, "stok setelah opname {$after} kg, seharusnya 3,5 kg");

        return "hasil hitung 3,5 kg diterapkan, stok sekarang {$after} kg";
    }

    private function rfq(array $c, string $tag): string
    {
        $order = $this->odoo->create('purchase.order', [
            'partner_id' => $c['supplier'], 'origin' => $tag,
            'order_line' => [[0, 0, ['product_id' => $c['product'], 'product_qty' => 10]]],
        ]);
        $row = $this->odoo->call('purchase.order', 'read', [$order], ['fields' => ['name', 'state']])[0];
        $this->expect(in_array($row['state'], ['draft', 'sent'], true), "status {$row['state']}");

        return "{$row['name']} dibuat sebagai RFQ ({$row['state']})";
    }

    private function qty(array $c): float
    {
        return (float) $this->odoo->call('product.product', 'read', [$c['product']], ['fields' => ['qty_available']])[0]['qty_available'];
    }

    private function step(string $label, callable $fn): void
    {
        try {
            $this->rows[] = [$label, 'OK', $fn()];
        } catch (Throwable $e) {
            $this->rows[] = [$label, 'GAGAL', mb_strimwidth($e->getMessage(), 0, 160, '…')];
        }
    }

    private function expect(bool $ok, string $detail): void
    {
        if (! $ok) {
            throw new \RuntimeException($detail);
        }
    }
}
