<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\ExpectedReceipt;
use App\Models\Submission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t, '2468');
    $this->receipt = makeExpectedReceipt($this->t);
});

function receiptDevice($test, string $kind = 'phone'): string
{
    [, $token] = makeDevice($test->t, $kind);
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->staff->id, 'pin' => '2468']);

    return $token;
}

function saveReceipt($test, string $token, array $data = [], ?int $receiptId = null)
{
    return $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/terima/'.($receiptId ?? $test->receipt->id), [
        'client_ref' => 'hp-r-0001',
        'lines' => [['move_id' => 70, 'received' => 5], ['move_id' => 71, 'received' => 10]],
        'photo' => UploadedFile::fake()->image('surat-jalan.jpg', 900, 1200),
        ...$data,
    ]);
}

it('lists the deliveries this outlet is waiting for', function () {
    $token = receiptDevice($this);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/terima')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Receipts')
            ->has('receipts', 1)
            ->where('receipts.0.supplier', 'CV Sumber Pangan')
            ->where('receipts.0.origin', 'P00034')
            ->where('receipts.0.items', 2));
});

it('shows the ordered lines of one delivery', function () {
    $token = receiptDevice($this);

    $this->withCookie(config('staff.device_cookie'), $token)->get("/staf/terima/{$this->receipt->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Receipt')
            ->where('receipt.origin', 'P00034')
            ->has('receipt.lines', 2)
            ->where('receipt.lines.0.product', 'Tenderloin'));
});

it('records the received quantities against the Odoo copy, not what the browser claims', function () {
    $token = receiptDevice($this);

    saveReceipt($this, $token, ['lines' => [
        ['move_id' => 70, 'received' => '4.8', 'ordered' => 1, 'product_id' => 999],
        ['move_id' => 71, 'received' => 10],
        ['move_id' => 999, 'received' => 50],
    ], 'note' => 'Daging agak kurang'])
        ->assertRedirect('/staf/beranda')
        ->assertSessionHas('notice', fn ($n) => str_contains($n, 'P00034') && str_contains($n, '1 barang berbeda'));

    $s = Submission::withoutTenancy()->sole();
    $p = $s->payload;
    expect($s->type->value)->toBe('receipt')
        ->and($s->status->value)->toBe('pending')
        ->and($s->staff_member_id)->toBe($this->staff->id)
        ->and($p['odoo_picking_id'])->toBe(7)
        ->and($p['lines'])->toHaveCount(2)
        ->and($p['lines'][0])->toMatchArray(['move_id' => 70, 'product_id' => 42, 'ordered' => 5, 'received' => 4.8, 'difference' => -0.2])
        ->and($p['differences'])->toBe(1)
        ->and($p['note'])->toBe('Daging agak kurang');
    Storage::disk('local')->assertExists($p['photo_path']);
    expect(ExpectedReceipt::withoutTenancy()->find($this->receipt->id)->submission_id)->toBe($s->id);
    Queue::assertPushed(PushSubmissionToOdoo::class);
});

it('takes a recorded delivery off the list', function () {
    $token = receiptDevice($this);
    saveReceipt($this, $token);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/terima')
        ->assertInertia(fn ($page) => $page->has('receipts', 0));
    $this->withCookie(config('staff.device_cookie'), $token)->get("/staf/terima/{$this->receipt->id}")
        ->assertRedirect('/staf/terima');
});

it('requires a photo of the delivery note', function () {
    $token = receiptDevice($this);

    saveReceipt($this, $token, ['photo' => null])->assertSessionHasErrors('photo');
    saveReceipt($this, $token, ['photo' => UploadedFile::fake()->create('nota.pdf', 20, 'application/pdf')])->assertSessionHasErrors('photo');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('needs a quantity for every ordered line and at least one item received', function () {
    $token = receiptDevice($this);

    saveReceipt($this, $token, ['lines' => [['move_id' => 70, 'received' => 5]]])->assertSessionHasErrors('lines');
    saveReceipt($this, $token, ['lines' => [['move_id' => 70, 'received' => 0], ['move_id' => 71, 'received' => 0]]])
        ->assertSessionHasErrors('lines');
    saveReceipt($this, $token, ['lines' => [['move_id' => 70, 'received' => -1], ['move_id' => 71, 'received' => 10]]])
        ->assertSessionHasErrors('lines.0.received');

    expect(Submission::withoutTenancy()->count())->toBe(0);
    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('stores a retried save only once', function () {
    $token = receiptDevice($this);

    saveReceipt($this, $token)->assertSessionHasNoErrors();
    saveReceipt($this, $token)->assertSessionHasNoErrors();

    expect(Submission::withoutTenancy()->count())->toBe(1);
    Queue::assertPushed(PushSubmissionToOdoo::class, 1);
});

it('does not let a second phone record the same delivery again', function () {
    $token = receiptDevice($this);
    saveReceipt($this, $token);

    saveReceipt($this, $token, ['client_ref' => 'hp-r-0002'])->assertSessionHasErrors('receipt');

    expect(Submission::withoutTenancy()->count())->toBe(1);
});

it('locks the shared tablet after each save', function () {
    $token = receiptDevice($this, 'tablet');

    saveReceipt($this, $token)->assertRedirect('/staf');

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')->assertRedirect('/staf');
});

it('shows waiting deliveries and recorded receipts on the home screen', function () {
    makeExpectedReceipt($this->t, ['odoo_picking_id' => 8, 'name' => 'WH/IN/00008', 'origin' => 'P00035', 'supplier' => 'UD Sayur Segar']);
    $token = receiptDevice($this);
    saveReceipt($this, $token);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('receipts.open', 1)
            ->where('receipts.next', 'UD Sayur Segar')
            ->where('recent.0.title', 'Terima P00034 · 2 barang'));
});

it('requires a staff PIN before recording a delivery', function () {
    [, $token] = makeDevice($this->t);

    saveReceipt($this, $token)->assertRedirect('/staf');
    expect(Submission::withoutTenancy()->count())->toBe(0);
});
