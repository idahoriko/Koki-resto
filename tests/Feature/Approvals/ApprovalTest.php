<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->held = makeSubmission($this->t, ['status' => 'held', 'payload' => [
        'product_name' => 'Tenderloin', 'uom' => 'kg', 'quantity' => 2.5,
        'odoo_product_id' => 42, 'estimated_value' => 462500, 'reason' => 'Salah masak',
    ]]);
});

it('lists held inputs in the approval inbox', function () {
    makeSubmission($this->t, ['status' => 'pending']);

    $this->actingAs($this->t['user'])->get('/persetujuan')->assertOk()
        ->assertInertia(fn ($page) => $page->component('approvals/Index')
            ->has('items', 1)
            ->where('items.0.id', $this->held->id)
            ->where('items.0.title', 'Tenderloin 2,5 kg')
            ->where('items.0.value', 462500)
            ->where('items.0.over_threshold', true));
});

it('approves a held input and queues it for Odoo', function () {
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->held->id}/setujui")
        ->assertRedirect()
        ->assertSessionHas('notice');

    $s = Submission::withoutTenancy()->find($this->held->id);
    expect($s->status->value)->toBe('pending')
        ->and($s->decided_by)->toBe($this->t['user']->id)
        ->and($s->decided_at)->not->toBeNull();
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $this->held->id);
});

it('rejects a held input with a reason and never sends it', function () {
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->held->id}/tolak", ['note' => 'Foto tidak jelas, catat ulang'])
        ->assertRedirect();

    $s = Submission::withoutTenancy()->find($this->held->id);
    expect($s->status->value)->toBe('rejected')
        ->and($s->decision_note)->toBe('Foto tidak jelas, catat ulang');
    Queue::assertNothingPushed();
});

it('requires a reason to reject', function () {
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->held->id}/tolak", ['note' => ''])
        ->assertSessionHasErrors('note');

    expect(Submission::withoutTenancy()->find($this->held->id)->status->value)->toBe('held');
});

it('does not decide an input twice', function () {
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->held->id}/setujui");
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->held->id}/tolak", ['note' => 'Terlambat'])
        ->assertSessionHasErrors('submission');

    expect(Submission::withoutTenancy()->find($this->held->id)->status->value)->toBe('pending');
    Queue::assertPushed(PushSubmissionToOdoo::class, 1);
});

it('only lets back office decide', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get('/persetujuan')->assertForbidden();
    $this->actingAs($viewer)->post("/persetujuan/{$this->held->id}/setujui")->assertForbidden();

    expect(Submission::withoutTenancy()->find($this->held->id)->status->value)->toBe('held');
});

it('needs a supplier before approving a purchase request', function () {
    $req = makePurchaseRequest($this->t);
    makeSupplier($this->t, 7, 'UJI F0 Supplier', [24]);

    $this->actingAs($this->t['user'])->post("/persetujuan/{$req->id}/setujui")->assertSessionHasErrors('odoo_partner_id');

    $this->actingAs($this->t['user'])->post("/persetujuan/{$req->id}/setujui", ['odoo_partner_id' => 7])->assertRedirect();
    expect(Submission::withoutTenancy()->find($req->id)->payload['odoo_partner_id'])->toBe(7);
});

it('shows staff that an input was rejected', function () {
    $staff = makeStaff($this->t, '2468');
    [, $token] = makeDevice($this->t);
    $this->held->forceFill(['staff_member_id' => $staff->id])->save();
    $this->actingAs($this->t['user'])->post("/persetujuan/{$this->held->id}/tolak", ['note' => 'Catat ulang']);
    auth()->logout();

    $cookie = config('staff.device_cookie');
    $this->withCookie($cookie, $token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => '2468']);
    $this->withCookie($cookie, $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('recent.0.status.label', 'Ditolak: Catat ulang'));
});

it('shows back office the photo of held waste', function () {
    Storage::fake('local');
    Storage::disk('local')->put('tenants/1/waste/abc.jpg', 'jpeg-bytes');
    $s = makeSubmission($this->t, ['status' => 'held', 'payload' => [...$this->held->payload, 'photo_path' => 'tenants/1/waste/abc.jpg']]);

    $this->actingAs($this->t['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.0.photo_url', null)
            ->where('items.1.photo_url', route('approvals.photo', $s->id)));

    $response = $this->actingAs($this->t['user'])->get(route('approvals.photo', $s->id))->assertOk();
    expect($response->streamedContent())->toBe('jpeg-bytes')
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('has no photo to show for an input without one', function () {
    $this->actingAs($this->t['user'])->get(route('approvals.photo', $this->held->id))->assertNotFound();
});

it('shows waste photos only to people who decide', function () {
    Storage::fake('local');
    Storage::disk('local')->put('tenants/1/waste/abc.jpg', 'jpeg-bytes');
    $s = makeSubmission($this->t, ['status' => 'held', 'payload' => [...$this->held->payload, 'photo_path' => 'tenants/1/waste/abc.jpg']]);
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get(route('approvals.photo', $s->id))->assertForbidden();
});
