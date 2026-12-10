<?php

namespace App\Console\Commands;

use App\Models\MenuCategory;
use App\Models\Tenant;
use App\Ordering\CategoryPhotos;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Http\File;

/**
 * Puts the first photos on the guest menu from a folder: foto.json lists, per category name, the featured photo and
 * its ribbon, the story box, and the small photo, as on the printed e-menu (the Obonk Solo 2025 set is in
 * database/data/foto-menu-obonk-solo/, cut from that PDF). Categories are matched by name in every tenant; one
 * that already has photos is left alone unless --timpa. Back office changes them afterwards on the Menu page.
 */
class KokiFotoMenu extends Command
{
    protected $signature = 'koki:foto-menu
        {folder? : Folder berisi foto.json dan fotonya (bawaan: e-menu Obonk Solo 2025)}
        {--timpa : Ganti juga foto kategori yang sudah diisi back office}';

    protected $description = 'Isi foto kategori di menu tamu dari folder (susunan e-menu)';

    public function handle(CurrentTenant $current, CategoryPhotos $photos): int
    {
        $folder = rtrim($this->argument('folder') ?? database_path('data/foto-menu-obonk-solo'), '/');
        $list = json_decode((string) @file_get_contents("{$folder}/foto.json"), true)['categories'] ?? null;
        if (! is_array($list)) {
            $this->error("{$folder}/foto.json tidak ditemukan atau tidak terbaca.");

            return self::FAILURE;
        }

        $missing = collect($list)->flatMap(fn ($e) => [$e['photo'] ?? null, $e['side_photo'] ?? null])->filter()
            ->reject(fn (string $f) => is_file("{$folder}/{$f}"))->unique();
        if ($missing->isNotEmpty()) {
            $this->error('Foto tidak ada di folder: '.$missing->implode(', ').'.');

            return self::FAILURE;
        }

        foreach (Tenant::orderBy('id')->get() as $tenant) {
            $current->run($tenant->id, function () use ($list, $folder, $photos) {
                $categories = MenuCategory::where('active', true)->get();
                foreach ($list as $entry) {
                    $category = $categories->first(fn (MenuCategory $c) => self::key($c->name) === self::key($entry['category'] ?? ''));
                    if (! $category) {
                        $this->line("Lewati {$entry['category']}: kategori tidak ada.");

                        continue;
                    }
                    if (($category->photo_path || $category->side_photo_path) && ! $this->option('timpa')) {
                        $this->line("Lewati {$category->name}: sudah ada foto.");

                        continue;
                    }

                    $file = fn (string $key) => isset($entry[$key]) ? new File("{$folder}/{$entry[$key]}") : null;
                    $photos->apply($category, [...$entry, 'remove_photo' => true, 'remove_side_photo' => true], $file('photo'), $file('side_photo'));
                    $this->info("Foto {$category->name} diisi.");
                }
            });
        }

        return self::SUCCESS;
    }

    /** "Steak Goreng / Crispy" and "steak goreng/crispy" are the same category. */
    private static function key(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }
}
