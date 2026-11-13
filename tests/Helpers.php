<?php

use App\Models\Device;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Models\Tenant;
use App\Models\User;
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
