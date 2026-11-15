<?php

use App\Models\Device;
use App\Models\ExpectedReceipt;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Models\Tenant;
use App\Models\User;
use App\Submissions\StockCountDifferences;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

/** @return array{tenant: Tenant, outlet: Outlet, user: User} */
function makeTenant(string $name = 'Tenant'): array
{
    $tenant = Tenant::factory()->create(['name' => $name]);
    $outlet = app(CurrentTenant::class)->run($tenant->id, fn () => Outlet::factory()->create(['tenant_id' => $tenant->id]));
    $user = User::factory()->create(['tenant_id' => $tenant->id]);

    return compact('tenant', 'outlet', 'user');
}

function makeSubmission(array $t, array $overrides = []): Submission
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => Submission::create([
        'tenant_id' => $t['tenant']->id,
        'outlet_id' => $t['outlet']->id,
        'type' => 'waste',
        'status' => 'pending',
        'client_ref' => (string) Str::uuid(),
        'payload' => ['odoo_product_id' => 42, 'quantity' => 1.5, 'reason' => 'Basi / busuk', 'estimated_value' => 60000],
        ...$overrides,
    ]));
}

function makeProduct(array $t, array $attrs = []): Product
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => Product::factory()->create([
        'tenant_id' => $t['tenant']->id,
        ...$attrs,
    ]));
}

/** Waste input as a device sends it. The server prices it from the product (Tenderloin, Rp 185.000/kg). */
function wastePayload(Product $product, float $quantity = 0.3): array
{
    return ['product_id' => $product->id, 'quantity' => $quantity, 'reason' => 'Basi / busuk'];
}

function makeStaff(array $t, string $pin = '1234', array $attrs = []): StaffMember
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => StaffMember::create([
        'tenant_id' => $t['tenant']->id,
        'outlet_id' => $t['outlet']->id,
        'name' => 'Dewi',
        'role' => 'kitchen',
        'pin_hash' => $pin,
        'active' => true,
        ...$attrs,
    ]));
}

/** @return array{0: Device, 1: string} a paired device and its cookie token */
function makeDevice(array $t, string $kind = 'phone', ?Outlet $outlet = null): array
{
    return app(CurrentTenant::class)->run($t['tenant']->id, function () use ($t, $kind, $outlet) {
        $device = Device::create([
            'outlet_id' => ($outlet ?? $t['outlet'])->id,
            'name' => $kind === 'tablet' ? 'Tablet dapur' : 'HP gudang',
            'kind' => $kind,
        ]);
        $device->issuePairingCode();

        return [$device, $device->completePairing()];
    });
}

/** An open delivery copied from Odoo: picking 7 (P00034) with Tenderloin 5 kg and Kentang beku 10 kg. */
function makeExpectedReceipt(array $t, array $attrs = [], ?Outlet $outlet = null): ExpectedReceipt
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => ExpectedReceipt::create([
        'outlet_id' => ($outlet ?? $t['outlet'])->id,
        'odoo_picking_id' => 7,
        'name' => 'WH/IN/00007',
        'origin' => 'P00034',
        'supplier' => 'CV Sumber Pangan',
        'scheduled_at' => now(),
        'lines' => [
            ['move_id' => 70, 'product_id' => 42, 'product' => 'Tenderloin', 'uom' => 'kg', 'ordered' => 5],
            ['move_id' => 71, 'product_id' => 43, 'product' => 'Kentang beku', 'uom' => 'kg', 'ordered' => 10],
        ],
        'synced_at' => now(),
        ...$attrs,
    ]));
}

/**
 * A held stock count at the outlet: Tenderloin counted 8 kg, Kentang beku 12,5 kg. With $system (Odoo quantity
 * per Odoo product id) the payload also carries the stock Odoo had at count time, as SnapshotStockCount writes it.
 */
function makeStockCount(array $t, ?array $system = null, array $overrides = []): Submission
{
    $payload = ['lines' => [
        ['product_id' => 1, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'unit_cost' => 185000, 'counted' => 8],
        ['product_id' => 2, 'odoo_product_id' => 43, 'product_name' => 'Kentang beku', 'uom' => 'kg', 'unit_cost' => 32000, 'counted' => 12.5],
    ], 'note' => null];

    if ($system !== null) {
        $payload = StockCountDifferences::withSystem($payload, $system, now());
    }

    return makeSubmission($t, ['type' => 'stock_count', 'status' => 'held', 'payload' => $payload, ...$overrides]);
}
