<?php

use App\Models\Submission;
use App\Submissions\RecordSubmission;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
});

it('does not show another tenant\'s waste photo', function () {
    Storage::disk('local')->put("tenants/{$this->b['tenant']->id}/waste/abc.jpg", 'jpeg-bytes');
    $heldB = makeSubmission($this->b, ['status' => 'held', 'payload' => [
        'odoo_product_id' => 42, 'quantity' => 2, 'estimated_value' => 370000, 'photo_path' => "tenants/{$this->b['tenant']->id}/waste/abc.jpg",
    ]]);

    $this->actingAs($this->a['user'])->get(route('approvals.photo', $heldB->id))->assertNotFound();
});

it('files a waste photo under the device tenant whatever the browser sends', function () {
    $staff = makeStaff($this->a, '2468');
    $product = makeProduct($this->a, ['name' => 'Tenderloin', 'unit_cost' => 185000]);
    [, $token] = makeDevice($this->a);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => '2468']);

    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/waste', [
        'client_ref' => 'hp-0001', 'product_id' => $product->id, 'quantity' => 1, 'reason' => 'Basi / busuk',
        'photo' => UploadedFile::fake()->image('waste.jpg'), 'tenant_id' => $this->b['tenant']->id,
        'photo_path' => "tenants/{$this->b['tenant']->id}/waste/x.jpg",
    ])->assertSessionHasNoErrors();

    $s = Submission::withoutTenancy()->sole();
    expect($s->tenant_id)->toBe($this->a['tenant']->id)
        ->and($s->payload['photo_path'])->toStartWith("tenants/{$this->a['tenant']->id}/waste/");
});

it('ignores a photo path sent to the submissions API', function () {
    $product = makeProduct($this->a, ['unit_cost' => 185000]);

    $this->actingAs($this->a['user'])->postJson('/submissions', [
        'client_ref' => 'api-1', 'type' => 'waste', 'outlet_id' => $this->a['outlet']->id,
        'payload' => [...wastePayload($product), 'photo_path' => "tenants/{$this->b['tenant']->id}/waste/x.jpg"],
    ])->assertCreated();

    expect(Submission::withoutTenancy()->sole()->payload['photo_path'])->toBeNull();
});

it('never records a photo from another tenant\'s folder', function () {
    $product = makeProduct($this->a, ['unit_cost' => 185000]);

    expect(fn () => app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => app(RecordSubmission::class)->handle([
        'client_ref' => 'x-1', 'type' => 'waste', 'outlet_id' => $this->a['outlet']->id,
        'payload' => [...wastePayload($product, 1), 'photo_path' => "tenants/{$this->b['tenant']->id}/waste/x.jpg"],
    ])))->toThrow(ValidationException::class);

    expect(Submission::withoutTenancy()->count())->toBe(0);
});
