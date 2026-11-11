<?php

use App\Models\Outlet;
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

function wastePayload(int $value = 60000): array
{
    return ['odoo_product_id' => 42, 'quantity' => 1.5, 'reason' => 'Basi / busuk', 'estimated_value' => $value];
}
