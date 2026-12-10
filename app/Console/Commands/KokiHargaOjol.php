<?php

namespace App\Console\Commands;

use App\Models\ChannelPrice;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Ordering\ChannelPrices;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * Loads the ojol prices (GrabFood, GoFood, ShopeeFood) of an outlet from a file made by tools/odoo12/harga_ojol.py
 * out of the Odoo 12 cashier pricelists. Dishes are matched by name in the outlet's menu and option extras by
 * "Group: Value"; a dish no longer in the file is no longer sold on that platform. Running again updates.
 */
class KokiHargaOjol extends Command
{
    protected $signature = 'koki:harga-ojol
        {outlet : Nama outlet (mis. "Obonk Solo"), dicari di semua tenant}
        {file? : JSON harga ojol (bawaan: database/data/harga-ojol-obonk-solo.json)}';

    protected $description = 'Isi harga GrabFood, GoFood, dan ShopeeFood outlet untuk QR ojol';

    public function handle(CurrentTenant $current): int
    {
        $file = $this->argument('file') ?? database_path('data/harga-ojol-obonk-solo.json');
        $channels = json_decode((string) @file_get_contents($file), true)['channels'] ?? null;
        if (! is_array($channels)) {
            $this->error("{$file} tidak ditemukan atau tidak terbaca.");

            return self::FAILURE;
        }
        $outlets = Outlet::withoutTenancy()->where('name', $this->argument('outlet'))->get();
        if ($outlets->isEmpty()) {
            $this->error("Outlet {$this->argument('outlet')} tidak ditemukan.");

            return self::FAILURE;
        }

        foreach ($outlets as $outlet) {
            $current->run($outlet->tenant_id, function () use ($outlet, $channels) {
                $menu = MenuItem::where('outlet_id', $outlet->id)->where('active', true)->get()->keyBy(fn (MenuItem $i) => self::key($i->name));
                foreach (array_intersect_key($channels, ChannelPrices::CHANNELS) as $channel => $list) {
                    $kept = [];
                    $missing = [];
                    foreach ($list['items'] ?? [] as $name => $entry) {
                        $item = $menu[self::key($name)] ?? null;
                        if (! $item) {
                            $missing[] = $name;

                            continue;
                        }
                        $extras = [];
                        foreach ($entry['extras'] ?? [] as $label => $extra) {
                            [$group, $value] = array_map('trim', explode(':', $label, 2)) + [1 => ''];
                            foreach ($item->options ?? [] as $o) {
                                foreach ($o['values'] as $v) {
                                    if (self::key($o['name']) === self::key($group) && self::key($v['name']) === self::key($value)) {
                                        $extras[(string) $v['id']] = $extra;
                                    }
                                }
                            }
                        }
                        ChannelPrice::updateOrCreate(['menu_item_id' => $item->id, 'channel' => $channel],
                            ['outlet_id' => $outlet->id, 'price' => $entry['price'], 'extras' => $extras ?: null]);
                        $kept[] = $item->id;
                    }
                    ChannelPrice::where('outlet_id', $outlet->id)->where('channel', $channel)->whereNotIn('menu_item_id', $kept)->delete();
                    $label = ChannelPrices::CHANNELS[$channel];
                    $this->info("{$outlet->name} {$label}: ".count($kept).' menu.'.($missing ? ' Tidak ada di menu outlet: '.implode(', ', $missing).'.' : ''));
                }
            });
        }

        return self::SUCCESS;
    }

    private static function key(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }
}
