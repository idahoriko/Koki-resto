<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use Illuminate\Support\Facades\Storage;

// Waste evidence in Odoo 20: the scrap move carries the staff reason as a scrap reason tag, and the photo is
// attached to it. A scrap move has no chatter, so the attachment description says who recorded what.

beforeEach(function () {
    Storage::fake('local');
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['product.product'][42] = ['id' => 42, 'uom_id' => [12, 'kg']];
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t);
});

function wasteWithPhoto($test, array $payload = []): Submission
{
    Storage::disk('local')->put('tenants/1/waste/abc.jpg', 'jpeg-bytes');

    return makeSubmission($test->t, ['staff_member_id' => $test->staff->id, 'payload' => [
        'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'quantity' => 1.5,
        'reason' => 'Basi / busuk', 'estimated_value' => 277500, 'note' => 'Bau asam',
        'photo_path' => 'tenants/1/waste/abc.jpg', ...$payload,
    ]]);
}

function pushWaste(Submission $s): void
{
    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);
}

it('tags the scrap move with the reason staff chose, creating the tag once', function () {
    pushWaste(makeSubmission($this->t));
    pushWaste(makeSubmission($this->t));

    expect($this->odoo->records['stock.scrap.reason.tag'])->toHaveCount(1)
        ->and($this->odoo->records['stock.scrap.reason.tag'][1]['name'])->toBe('Basi / busuk')
        ->and($this->odoo->records['stock.move'][1]['scrap_reason_tag_ids'])->toBe([[6, 0, [1]]])
        ->and($this->odoo->records['stock.move'][2]['scrap_reason_tag_ids'])->toBe([[6, 0, [1]]]);
});

it('uses a reason tag back office already made in Odoo', function () {
    $this->odoo->records['stock.scrap.reason.tag'][5] = ['id' => 5, 'name' => 'Basi / busuk'];

    pushWaste(makeSubmission($this->t));

    expect($this->odoo->records['stock.scrap.reason.tag'])->toHaveCount(1)
        ->and($this->odoo->records['stock.move'][1]['scrap_reason_tag_ids'])->toBe([[6, 0, [5]]]);
});

it('attaches the waste photo to the scrap move with who recorded it', function () {
    $s = wasteWithPhoto($this);

    pushWaste($s);

    $attachment = array_values($this->odoo->records['ir.attachment'])[0];
    expect($attachment)->toMatchArray(['res_model' => 'stock.move', 'res_id' => 1, 'mimetype' => 'image/jpeg', 'name' => "Waste APP:{$s->id}.jpg"])
        ->and(base64_decode($attachment['raw']))->toBe('jpeg-bytes')
        ->and($attachment['description'])->toContain('Tenderloin 1,5 kg')->toContain('Basi / busuk')->toContain('Dewi')->toContain('Bau asam');
    // Attached before the scrap is done, so a stock shortage still leaves the evidence on the draft move.
    expect(array_search('create ir.attachment', $this->odoo->calls))->toBeLessThan(array_search('action_scrap stock.move', $this->odoo->calls));
});

it('attaches the photo once when the job runs again', function () {
    $s = wasteWithPhoto($this);
    pushWaste($s);

    Submission::withoutTenancy()->whereKey($s->id)->update(['status' => 'pending']);
    pushWaste($s);

    expect($this->odoo->records['ir.attachment'])->toHaveCount(1)
        ->and($this->odoo->records['stock.move'])->toHaveCount(1);
});

it('stops when the photo is gone from the server instead of scrapping without it', function () {
    $s = wasteWithPhoto($this);
    Storage::disk('local')->delete('tenants/1/waste/abc.jpg');

    expect(fn () => pushWaste($s))->toThrow(OdooException::class, 'Foto waste');
    expect($this->odoo->records['stock.move'][1]['state'] ?? null)->not->toBe('done');
});

it('scraps waste without a photo as before', function () {
    pushWaste(makeSubmission($this->t));

    expect($this->odoo->records['ir.attachment'] ?? [])->toBe([])
        ->and($this->odoo->records['stock.move'][1]['state'])->toBe('done');
});
