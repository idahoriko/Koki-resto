<?php

namespace App\Http\Controllers;

use App\Models\MenuCategory;
use App\Ordering\CategoryPhotos;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * The guest menu's category photos (CategoryPhotos): back office keeps them on the Menu page, and anyone may load
 * them, as the guest menu itself is public. Only files a category of that tenant shows are served.
 */
class MenuPhotoController extends Controller
{
    public function update(Request $request, MenuCategory $menuCategory, CategoryPhotos $photos): RedirectResponse
    {
        Gate::authorize('manage-menu');

        $image = ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:'.config('ordering.menu_photo_max_kb')];
        $data = $request->validate([
            'photo' => $image,
            'side_photo' => $image,
            'remove_photo' => ['nullable', 'boolean'],
            'remove_side_photo' => ['nullable', 'boolean'],
            ...array_map(fn (int $max) => ['nullable', 'string', "max:{$max}"], MenuCategory::PHOTO_TEXTS),
        ], [], [
            'photo' => 'foto utama', 'side_photo' => 'foto kecil', 'photo_title' => 'nama di pita', 'photo_subtitle' => 'keterangan pita',
            'story_title' => 'judul cerita', 'story_text' => 'cerita', 'side_caption' => 'label foto kecil',
        ]);

        $photos->apply($menuCategory, $data, $request->file('photo'), $request->file('side_photo'));

        return back()->with('notice', "Foto {$menuCategory->name} disimpan. Halaman menu tamu langsung memakainya.");
    }

    public function show(int $tenant, string $file, CurrentTenant $current): Response
    {
        $path = CategoryPhotos::path($tenant, $file);
        abort_unless($current->run($tenant, fn () => CategoryPhotos::inUse($path)) && CategoryPhotos::disk()->exists($path), 404);

        $response = CategoryPhotos::disk()->response($path);
        // The name is the file's content, so it never changes under this address.
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->headers->addCacheControlDirective('immutable');

        return $response;
    }
}
