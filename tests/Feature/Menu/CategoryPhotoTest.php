<?php

use App\Models\MenuCategory;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Photos on the guest menu are laid out like the printed e-menu: per category one large photo of a featured dish with
// its name on a ribbon, an optional story box ("Daging sapi wagyu…"), and a small captioned photo. The dishes
// themselves stay a text list. Photos are only for the guest page, so they live in the app, not in Odoo.

beforeEach(function () {
    Storage::fake('local');
    $this->t = makeTenant();
    $this->steak = makeMenuCategory($this->t, ['name' => 'Steak Wagyu & Import', 'sequence' => 1]);
    $this->drinks = makeMenuCategory($this->t, ['name' => 'Juice', 'sequence' => 2, 'station' => 'bar']);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $this->steak->id, 'name' => 'Sirloin Wagyu']);
    makeMenuItem($this->t, ['menu_category_id' => $this->drinks->id, 'name' => 'Jus Jeruk', 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
});

function categoryPhoto(array $overrides = []): array
{
    return [
        'photo' => UploadedFile::fake()->image('steak.jpg', 1600, 900),
        'photo_title' => 'Sirloin Wagyu',
        'photo_subtitle' => 'with Mushroom ala Obonk',
        'story_title' => 'Daging sapi wagyu',
        'story_text' => 'Daging sapi ras dari Jepang yang diternak di Australia.',
        'side_photo' => UploadedFile::fake()->image('kecil.jpg', 800, 800),
        'side_caption' => 'Steak Mushroom',
        ...$overrides,
    ];
}

it('lets back office put photos and their labels on a category', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto())
        ->assertRedirect()->assertSessionHas('notice');

    $c = $this->steak->fresh();
    $tenant = $this->t['tenant']->id;
    expect($c->photo_path)->toMatch("#^tenants/{$tenant}/menu/[0-9a-f]{64}\\.jpg$#")
        ->and($c->side_photo_path)->toMatch("#^tenants/{$tenant}/menu/[0-9a-f]{64}\\.jpg$#")
        ->and($c->photo_title)->toBe('Sirloin Wagyu')
        ->and($c->photo_subtitle)->toBe('with Mushroom ala Obonk')
        ->and($c->story_title)->toBe('Daging sapi wagyu')
        ->and($c->side_caption)->toBe('Steak Mushroom');
    Storage::disk('local')->assertExists([$c->photo_path, $c->side_photo_path]);
});

it('shows the photos on the guest menu, the ribbon opening its dish', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto());
    $c = $this->steak->fresh();
    auth()->logout();

    $this->get("/m/{$this->table->qr_code}")->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('categories.0.feature', [
                'photo' => route('menu.photo', [$this->t['tenant']->id, basename($c->photo_path)]),
                'title' => 'Sirloin Wagyu',
                'subtitle' => 'with Mushroom ala Obonk',
                'dish_id' => $this->sirloin->id,
            ])
            ->where('categories.0.story', ['title' => 'Daging sapi wagyu', 'text' => 'Daging sapi ras dari Jepang yang diternak di Australia.'])
            ->where('categories.0.side', [
                'photo' => route('menu.photo', [$this->t['tenant']->id, basename($c->side_photo_path)]),
                'caption' => 'Steak Mushroom',
                'dish_id' => null,
            ])
            ->where('categories.1.feature', null)
            ->where('categories.1.story', null)
            ->where('categories.1.side', null));
});

it('serves a category photo to anyone, cached for a long time', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto());
    $path = $this->steak->fresh()->photo_path;
    auth()->logout();

    $response = $this->get(route('menu.photo', [$this->t['tenant']->id, basename($path)]))->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('public');

    $this->get(route('menu.photo', [$this->t['tenant']->id, str_repeat('a', 64).'.jpg']))->assertNotFound();
    $this->get("/foto-menu/{$this->t['tenant']->id}/..%2F..%2F.env")->assertNotFound();
});

it('replaces and removes photos, and drops files nobody uses', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto());
    $old = $this->steak->fresh();

    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", [
        'photo' => UploadedFile::fake()->image('baru.jpg', 1200, 700),
        'photo_title' => 'Ribeye Wagyu',
        'remove_side_photo' => true,
    ])->assertRedirect();

    $c = $this->steak->fresh();
    expect($c->photo_path)->not->toBe($old->photo_path)
        ->and($c->photo_title)->toBe('Ribeye Wagyu')
        ->and($c->photo_subtitle)->toBeNull()
        ->and($c->side_photo_path)->toBeNull()
        ->and($c->side_caption)->toBeNull();
    Storage::disk('local')->assertMissing([$old->photo_path, $old->side_photo_path]);
    Storage::disk('local')->assertExists($c->photo_path);
    $this->get(route('menu.photo', [$this->t['tenant']->id, basename($old->photo_path)]))->assertNotFound();

    // Labels only: the photo stays.
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", ['photo_title' => 'Sirloin Wagyu'])->assertRedirect();
    expect($this->steak->fresh()->photo_path)->toBe($c->photo_path);

    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", ['remove_photo' => true])->assertRedirect();
    expect($this->steak->fresh())->photo_path->toBeNull()->photo_title->toBeNull();
    Storage::disk('local')->assertMissing($c->photo_path);
});

it('keeps a file another category still shows', function () {
    $file = UploadedFile::fake()->image('sama.jpg', 800, 600);
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", ['photo' => $file]);
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->drinks->id}/foto", ['side_photo' => $file]);
    $path = $this->steak->fresh()->photo_path;
    expect($this->drinks->fresh()->side_photo_path)->toBe($path);

    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", ['remove_photo' => true]);

    Storage::disk('local')->assertExists($path);
});

it('takes only pictures of a sensible size', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", [
        'photo' => UploadedFile::fake()->create('menu.pdf', 100, 'application/pdf'),
    ])->assertSessionHasErrors('photo');
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", [
        'side_photo' => UploadedFile::fake()->image('besar.jpg')->size(5000),
    ])->assertSessionHasErrors('side_photo');
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", [
        'story_text' => str_repeat('a', 401),
    ])->assertSessionHasErrors('story_text');

    expect($this->steak->fresh()->photo_path)->toBeNull();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('does not let other roles change the photos', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto())->assertForbidden();

    expect($this->steak->fresh()->photo_path)->toBeNull();
});

it('lists the photos on the back office menu page', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto());

    $this->actingAs($this->t['user'])->get('/menu')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('categories.0.photos.photo_title', 'Sirloin Wagyu')
            ->where('categories.0.photos.side_caption', 'Steak Mushroom')
            ->where('categories.0.photos.photo', fn ($url) => str_contains($url, '/foto-menu/'))
            ->where('categories.1.photos.photo', null));
});

it('keeps the photos when the menu is synced again', function () {
    $this->actingAs($this->t['user'])->post("/menu/kategori/{$this->steak->id}/foto", categoryPhoto());
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => MenuCategory::find($this->steak->id)->update(['name' => 'Steak Wagyu', 'sequence' => 4]));

    expect($this->steak->fresh())->photo_title->toBe('Sirloin Wagyu')->photo_path->not->toBeNull();
});

it('fills the first photos from a folder, matched by category name', function () {
    $dir = storage_path('framework/testing/foto-awal');
    @mkdir($dir, 0777, true);
    $big = UploadedFile::fake()->image('a.jpg', 800, 450);
    $small = UploadedFile::fake()->image('b.jpg', 400, 400);
    copy($big->getPathname(), "{$dir}/wagyu.jpg");
    copy($small->getPathname(), "{$dir}/wagyu-kecil.jpg");
    file_put_contents("{$dir}/foto.json", json_encode(['categories' => [
        ['category' => 'steak wagyu & import', 'photo' => 'wagyu.jpg', 'photo_title' => 'Sirloin Wagyu', 'side_photo' => 'wagyu-kecil.jpg', 'side_caption' => 'Steak Mushroom'],
        ['category' => 'Tidak ada', 'photo' => 'wagyu.jpg'],
    ]]));

    $this->artisan('koki:foto-menu', ['folder' => $dir])->assertSuccessful();
    $c = $this->steak->fresh();
    expect($c->photo_title)->toBe('Sirloin Wagyu')->and($c->side_caption)->toBe('Steak Mushroom');
    Storage::disk('local')->assertExists([$c->photo_path, $c->side_photo_path]);

    // Photos back office already chose are left alone unless asked.
    $c->update(['photo_title' => 'Pilihan back office']);
    $this->artisan('koki:foto-menu', ['folder' => $dir])->assertSuccessful();
    expect($c->fresh()->photo_title)->toBe('Pilihan back office');
    $this->artisan('koki:foto-menu', ['folder' => $dir, '--timpa' => true])->assertSuccessful();
    expect($c->fresh()->photo_title)->toBe('Sirloin Wagyu');
});
