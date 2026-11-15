<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Outlet;
use App\Models\Submission;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-15 03:00:00', 'UTC'));
    $this->t = makeTenant();
    $this->request = makePurchaseRequest($this->t);
    makeSupplier($this->t, 5, 'CV Sumber Pangan', [24]);
    makeSupplier($this->t, 6, 'UD Sayur Bali', [25]);
});

it('shows what was asked for, by when, and an estimate from the last cost', function () {
    $this->actingAs($this->t['user'])->get('/persetujuan')->assertOk()
        ->assertInertia(fn ($page) => $page->where('items.0.id', $this->request->id)
            ->where('items.0.type_label', 'Minta barang')
            ->where('items.0.title', '2 barang · untuk Senin, 16 Nov')
            ->where('items.0.value', 1325000)
            ->where('items.0.needs_supplier', true)
            ->has('items.0.request_lines', 2)
            ->where('items.0.request_lines.0', ['product' => 'Tenderloin', 'quantity' => 5, 'uom' => 'kg', 'value' => 925000]));
});

it('offers only the suppliers Odoo has for the outlet\'s company', function () {
    $this->actingAs($this->t['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.0.suppliers', [['id' => 5, 'name' => 'CV Sumber Pangan']]));
});

it('approves with a supplier from the list and queues the RFQ', function () {
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->request->id}/setujui", ['odoo_partner_id' => 5])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $s = Submission::withoutTenancy()->find($this->request->id);
    expect($s->status->value)->toBe('pending')
        ->and($s->payload['odoo_partner_id'])->toBe(5)
        ->and($s->payload['supplier_name'])->toBe('CV Sumber Pangan')
        ->and($s->payload['lines'])->toHaveCount(2);
    Queue::assertPushed(PushSubmissionToOdoo::class);
});

it('needs a supplier that the outlet\'s company can buy from', function () {
    $post = fn (array $data) => $this->actingAs($this->t['user'])->post("/persetujuan/{$this->request->id}/setujui", $data);

    $post([])->assertSessionHasErrors('odoo_partner_id');
    $post(['odoo_partner_id' => 6])->assertSessionHasErrors('odoo_partner_id');
    $post(['odoo_partner_id' => 999])->assertSessionHasErrors('odoo_partner_id');

    expect(Submission::withoutTenancy()->find($this->request->id)->status->value)->toBe('held');
    Queue::assertNothingPushed();
});

it('lets an outlet in another company use that company\'s suppliers', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create([
        'tenant_id' => $this->t['tenant']->id, 'odoo_company_id' => 25,
    ]));
    $req = makePurchaseRequest($this->t, ['outlet_id' => $bali->id]);

    $this->actingAs($this->t['user'])->post("/persetujuan/{$req->id}/setujui", ['odoo_partner_id' => 6])->assertSessionHasNoErrors();

    expect(Submission::withoutTenancy()->find($req->id)->payload['supplier_name'])->toBe('UD Sayur Bali');
});
