<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Jobs\SnapshotStockCount;
use App\Models\Submission;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t, '2468');
    $this->tenderloin = makeProduct($this->t, ['name' => 'Tenderloin', 'odoo_product_id' => 42, 'unit_cost' => 185000]);
    $this->kentang = makeProduct($this->t, ['name' => 'Kentang beku', 'odoo_product_id' => 43, 'unit_cost' => 32000, 'category' => 'Sayur & umbi']);
});

function countDevice($test, string $kind = 'phone'): string
{
    [, $token] = makeDevice($test->t, $kind);
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->staff->id, 'pin' => '2468']);

    return $token;
}

function saveCount($test, string $token, array $data = [])
{
    return $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/hitung', [
        'client_ref' => 'hp-c-0001',
        'lines' => [
            ['product_id' => $test->tenderloin->id, 'counted' => 8],
            ['product_id' => $test->kentang->id, 'counted' => '12.5'],
        ],
        ...$data,
    ]);
}

it('shows the products to count without any stock or cost figures', function () {
    $token = countDevice($this);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/hitung')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/StockCount')
            ->has('products', 2)
            ->has('products.0', fn (AssertableInertia $p) => $p->hasAll(['id', 'name', 'uom', 'category'])));
});

it('holds the count for back office, priced on the server, and asks Odoo for its stock', function () {
    $token = countDevice($this);

    saveCount($this, $token, ['lines' => [
        ['product_id' => $this->tenderloin->id, 'counted' => 8, 'unit_cost' => 1, 'odoo_product_id' => 999],
        ['product_id' => $this->kentang->id, 'counted' => '12.5'],
    ], 'note' => 'Chiller 2 belum'])
        ->assertRedirect('/staf/beranda')
        ->assertSessionHas('notice', fn ($n) => str_contains($n, '2 barang') && str_contains($n, 'back office'));

    $s = Submission::withoutTenancy()->sole();
    expect($s->type->value)->toBe('stock_count')
        ->and($s->status->value)->toBe('held')
        ->and($s->staff_member_id)->toBe($this->staff->id)
        ->and($s->payload['lines'][0])->toMatchArray([
            'product_id' => $this->tenderloin->id, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin',
            'uom' => 'kg', 'unit_cost' => 185000, 'counted' => 8,
        ])
        ->and($s->payload['lines'][1]['counted'])->toBe(12.5)
        ->and($s->payload['note'])->toBe('Chiller 2 belum');
    Queue::assertPushed(SnapshotStockCount::class, fn ($job) => $job->submissionId === $s->id);
    Queue::assertNotPushed(PushSubmissionToOdoo::class);
});

it('keeps only what was counted, including a count of zero', function () {
    $token = countDevice($this);

    saveCount($this, $token, ['lines' => [['product_id' => $this->kentang->id, 'counted' => 0]]]);

    expect(Submission::withoutTenancy()->sole()->payload['lines'])->toHaveCount(1)
        ->and(Submission::withoutTenancy()->sole()->payload['lines'][0]['counted'])->toBe(0);
});

it('needs at least one counted item, each item once, and no negative amounts', function () {
    $token = countDevice($this);

    saveCount($this, $token, ['lines' => []])->assertSessionHasErrors('lines');
    saveCount($this, $token, ['lines' => [
        ['product_id' => $this->kentang->id, 'counted' => 1],
        ['product_id' => $this->kentang->id, 'counted' => 2],
    ]])->assertSessionHasErrors('lines.1.product_id');
    saveCount($this, $token, ['lines' => [['product_id' => $this->kentang->id, 'counted' => -1]]])
        ->assertSessionHasErrors('lines.0.counted');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('stores a retried save only once', function () {
    $token = countDevice($this);

    saveCount($this, $token);
    saveCount($this, $token);

    expect(Submission::withoutTenancy()->count())->toBe(1);
    Queue::assertPushed(SnapshotStockCount::class, 1);
});

it('locks the shared tablet after each save', function () {
    $token = countDevice($this, 'tablet');

    saveCount($this, $token)->assertRedirect('/staf');

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')->assertRedirect('/staf');
});

it('shows the count on the home screen as waiting for approval', function () {
    $token = countDevice($this);
    saveCount($this, $token);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('recent.0.title', 'Hitung stok · 2 barang')
            ->where('recent.0.status.label', 'Menunggu persetujuan'));
});
