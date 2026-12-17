<?php

use App\Models\Device;
use App\Models\DiningTable;
use App\Models\ExpectedReceipt;
use App\Models\GuestOrder;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OptionGroup;
use App\Models\OptionValue;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Ordering\PlaceGuestOrder;
use App\Recipes\ImportRecipes;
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

/** Another outlet of the tenant made by makeTenant(). */
function makeOutlet(array $t, array $attrs = []): Outlet
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $t['tenant']->id, ...$attrs]));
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

/** A held request from the outlet: Tenderloin 5 kg and Kentang beku 12,5 kg, needed on 16 Nov 2026. */
function makePurchaseRequest(array $t, array $overrides = []): Submission
{
    return makeSubmission($t, ['type' => 'purchase_request', 'status' => 'held', 'payload' => [
        'lines' => [
            ['product_id' => 1, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'quantity' => 5, 'unit_cost' => 185000, 'estimated_value' => 925000],
            ['product_id' => 2, 'odoo_product_id' => 43, 'product_name' => 'Kentang beku', 'uom' => 'kg', 'quantity' => 12.5, 'unit_cost' => 32000, 'estimated_value' => 400000],
        ],
        'estimated_value' => 1325000,
        'needed_by' => '2026-11-16',
        'note' => 'Untuk acara Sabtu',
    ], ...$overrides]);
}

/** A supplier copied from Odoo, visible to the given Odoo companies. */
function makeSupplier(array $t, int $odooPartnerId, string $name, array $companyIds): Supplier
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => Supplier::create([
        'odoo_partner_id' => $odooPartnerId,
        'name' => $name,
        'odoo_company_ids' => $companyIds,
        'synced_at' => now(),
    ]));
}

/** A POS category copied from Odoo. */
function makeMenuCategory(array $t, array $attrs = []): MenuCategory
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => MenuCategory::factory()->create([
        'tenant_id' => $t['tenant']->id,
        ...$attrs,
    ]));
}

/** A menu item of the tenant's outlet (Sirloin Wagyu, Rp 179.000 + PB1 unless overridden). */
function makeMenuItem(array $t, array $attrs = []): MenuItem
{
    $category = $attrs['menu_category_id'] ?? makeMenuCategory($t)->id;

    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => MenuItem::factory()->create([
        'tenant_id' => $t['tenant']->id,
        'outlet_id' => $t['outlet']->id,
        'menu_category_id' => $category,
        ...$attrs,
    ]));
}

/**
 * A group of the tenant's shared list of choices (an Odoo no-variant attribute) with its values, as SyncMenu copies
 * them: $values maps the Odoo value id to its name, in order.
 *
 * @param  array<int, string>  $values
 */
function makeOptionGroup(array $t, array $attrs, array $values = []): OptionGroup
{
    return app(CurrentTenant::class)->run($t['tenant']->id, function () use ($t, $attrs, $values) {
        $group = OptionGroup::create(['tenant_id' => $t['tenant']->id, 'multi' => false, 'sequence' => 0, ...$attrs]);
        $n = 0;
        foreach ($values as $odooId => $name) {
            OptionValue::create(['tenant_id' => $t['tenant']->id, 'option_group_id' => $group->id, 'odoo_value_id' => $odooId, 'name' => $name, 'sequence' => ++$n]);
        }

        return $group->load('values');
    });
}

/** A table of the tenant's outlet with its QR code. */
function makeDiningTable(array $t, array $attrs = []): DiningTable
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => DiningTable::factory()->create([
        'tenant_id' => $t['tenant']->id,
        'outlet_id' => $t['outlet']->id,
        ...$attrs,
    ]));
}

/**
 * A guest order from the QR on the table, as PlaceGuestOrder keeps it (the outlet takes QR orders).
 *
 * @param  array<int, array{item_id: int, qty: int, option_ids?: array<int, int>, note?: ?string}>  $lines
 */
function makeGuestOrder(array $t, DiningTable $table, array $lines, array $attrs = []): GuestOrder
{
    return app(CurrentTenant::class)->run($t['tenant']->id, function () use ($table, $lines, $attrs) {
        $table = DiningTable::find($table->id);
        $table->outlet->forceFill(['qr_ordering' => true])->save();
        $order = app(PlaceGuestOrder::class)->handle($table, (string) Str::uuid(), array_map(fn ($l) => ['option_ids' => [], ...$l], $lines), ['name' => 'Tamu', 'phone' => '6281200000001']);
        $order->forceFill($attrs)->save();

        return $order;
    });
}

/**
 * A recipe book as tools/resep/baca_resep.py writes it. Each recipe: [sheet, name, lines, extra]; a line:
 * [name, qty, unit] (qty null = unreadable).
 */
function recipeBook(array $recipes, string $book = 'OBONK SOLO'): array
{
    return ['file' => "STANDAR RESEP {$book}.xlsx", 'book' => $book, 'recipes' => array_map(fn ($r) => [
        'sheet' => $r[0], 'cell' => 'A1', 'name' => $r[1], 'variant' => $r[3]['variant'] ?? null,
        'yield' => $r[3]['yield'] ?? null, 'note' => $r[3]['note'] ?? null,
        'lines' => array_map(fn ($l) => ['name' => $l[0], 'qty' => $l[1], 'unit' => $l[2], 'section' => null, 'note' => null], $r[2]),
    ], $recipes)];
}

/** Imports a recipe book into an outlet of the tenant, or into its central kitchen (no outlet). */
function importRecipeBook(array $t, array $book, ?Outlet $outlet = null): array
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => app(ImportRecipes::class)->import($book, $outlet));
}
