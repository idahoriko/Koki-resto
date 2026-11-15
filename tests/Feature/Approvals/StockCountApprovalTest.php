<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
});

it('shows each counted item with Odoo stock, the count, and the difference in rupiah', function () {
    makeStockCount($this->t, [42 => 10, 43 => 0]);

    $this->actingAs($this->t['user'])->get('/persetujuan')->assertOk()
        ->assertInertia(fn ($page) => $page->where('items.0.type', 'stock_count')
            ->where('items.0.title', '2 barang · 2 selisih')
            ->where('items.0.value', 30000)
            ->where('items.0.ready', true)
            ->has('items.0.count_lines', 2)
            // Largest difference in rupiah first.
            ->where('items.0.count_lines.0.product', 'Kentang beku')
            ->where('items.0.count_lines.1', [
                'product' => 'Tenderloin', 'uom' => 'kg', 'system' => 10, 'counted' => 8,
                'difference' => -2, 'value' => -370000, 'percent' => -20, 'flagged' => true,
            ]));
});

it('waits for the Odoo stock before a count can be approved', function () {
    $s = makeStockCount($this->t);

    $this->actingAs($this->t['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.0.ready', false));
    $this->actingAs($this->t['user'])->post("/persetujuan/{$s->id}/setujui")->assertSessionHasErrors('submission');

    expect(Submission::withoutTenancy()->find($s->id)->status->value)->toBe('held');
    Queue::assertNothingPushed();
});

it('queues an approved count for Odoo', function () {
    $s = makeStockCount($this->t, [42 => 10, 43 => 0]);

    $this->actingAs($this->t['user'])->post("/persetujuan/{$s->id}/setujui")->assertSessionHasNoErrors();

    expect(Submission::withoutTenancy()->find($s->id)->status->value)->toBe('pending');
    Queue::assertPushed(PushSubmissionToOdoo::class);
});
