<?php

namespace App\Ordering;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\File\File;

/**
 * The guest menu's photos, laid out like the printed e-menu: per category one large photo of a featured dish with
 * its name on a ribbon (photo_title, photo_subtitle "with Mushroom ala Obonk"), a story box (story_title, story_text)
 * and a small captioned photo. Only for the guest page, so they stay in the app and never go to Odoo.
 *
 * Files are named after their content under tenants/<id>/menu/ on config('ordering.menu_photo_disk'), so the same
 * picture on two categories is one file and a replaced photo gets a new address (cached for a year by browsers).
 */
final class CategoryPhotos
{
    public const FOLDER = 'menu';

    public static function disk(): Filesystem
    {
        return Storage::disk(config('ordering.menu_photo_disk'));
    }

    public static function path(int $tenantId, string $file): string
    {
        return "tenants/{$tenantId}/".self::FOLDER."/{$file}";
    }

    /**
     * Back office's change to a category's photos. A new file replaces the photo; remove_* takes it away with its
     * labels. The labels are the form's as sent (an empty field clears one). Files no category uses any more are deleted.
     *
     * @param  array<string, mixed>  $data  validated labels and remove_photo / remove_side_photo
     */
    public function apply(MenuCategory $category, array $data, ?File $photo = null, ?File $side = null): void
    {
        $before = array_filter([$category->photo_path, $category->side_photo_path]);

        foreach (MenuCategory::PHOTO_TEXTS as $field => $max) {
            $text = trim((string) ($data[$field] ?? ''));
            $category->{$field} = $text === '' ? null : mb_substr($text, 0, $max);
        }

        if ($photo) {
            $category->photo_path = $this->store($category->tenant_id, $photo);
        } elseif (! empty($data['remove_photo'])) {
            $category->fill(['photo_path' => null, 'photo_title' => null, 'photo_subtitle' => null]);
        }

        if ($side) {
            $category->side_photo_path = $this->store($category->tenant_id, $side);
        } elseif (! empty($data['remove_side_photo'])) {
            $category->fill(['side_photo_path' => null, 'side_caption' => null]);
        }

        $category->save();

        $this->dropUnused($category->tenant_id, $before);
    }

    /** The file under the tenant's menu folder, named after its content; stored once. */
    public function store(int $tenantId, File $file): string
    {
        $ext = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $name = hash_file('sha256', $file->getRealPath()).'.'.$ext;
        $path = self::path($tenantId, $name);

        if (! self::disk()->exists($path)) {
            self::disk()->putFileAs(dirname($path), $file, $name);
        }

        return $path;
    }

    /** Whether a category of the current tenant still shows the file (the only files /foto-menu serves). */
    public static function inUse(string $path): bool
    {
        return MenuCategory::where(fn ($q) => $q->where('photo_path', $path)->orWhere('side_photo_path', $path))->exists();
    }

    /** @param  string[]  $paths */
    private function dropUnused(int $tenantId, array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            if (str_starts_with($path, self::path($tenantId, '')) && ! self::inUse($path)) {
                self::disk()->delete($path);
            }
        }
    }

    public static function url(MenuCategory $category, ?string $path): ?string
    {
        return $path ? route('menu.photo', [$category->tenant_id, basename($path)]) : null;
    }

    /** For the back office form. */
    public static function forOffice(MenuCategory $c): array
    {
        return [
            'photo' => self::url($c, $c->photo_path),
            'side_photo' => self::url($c, $c->side_photo_path),
            ...$c->only(array_keys(MenuCategory::PHOTO_TEXTS)),
        ];
    }

    /**
     * For the guest page: the featured photo with its ribbon, the story box and the small photo, or null each. A label
     * naming one of the outlet's dishes opens that dish when tapped.
     *
     * @param  Collection<int, MenuItem>  $dishes  the outlet's dishes on the menu, this category's first
     * @return array{feature: ?array, story: ?array, side: ?array}
     */
    public static function forGuest(MenuCategory $c, Collection $dishes): array
    {
        $dish = function (?string $label) use ($dishes): ?int {
            $key = self::key($label);

            return $key === '' ? null : $dishes->first(fn (MenuItem $i) => self::key($i->name) === $key)?->id;
        };

        return [
            'feature' => $c->photo_path ? [
                'photo' => self::url($c, $c->photo_path),
                'title' => $c->photo_title,
                'subtitle' => $c->photo_subtitle,
                'dish_id' => $dish($c->photo_title),
            ] : null,
            'story' => $c->story_text ? ['title' => $c->story_title, 'text' => $c->story_text] : null,
            'side' => $c->side_photo_path ? [
                'photo' => self::url($c, $c->side_photo_path),
                'caption' => $c->side_caption,
                'dish_id' => $dish($c->side_caption),
            ] : null,
        ];
    }

    /** "Sirloin  wagyu" and "SIRLOIN WAGYU" are the same dish. */
    private static function key(?string $name): string
    {
        return preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $name)));
    }
}
