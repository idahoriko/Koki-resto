<?php

namespace App\Ordering;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Submission;
use App\Odoo\Sync\SyncMenu;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeping an outlet's menu, for its manager (Staff\MenuManageController) and back office (MenuController). Odoo stays
 * the record of the menu (the cashier bills from it), so changes reach it as menu_change Submissions written by
 * MenuChangeWriter:
 * - "kosong" (unavailable until reopened) is the app's own, at once;
 * - a new name, description or category goes to Odoo at once;
 * - a new dish, a new price, and removing a dish wait for back office approval when the manager asks (ChangedBy);
 * - choices (DishOptions: groups of the shared list, their values and extra prices) go at once, except a new or changed
 *   extra price, which waits for approval like the dish's price.
 * Prices are typed as the outlet's menu shows them (with or without tax, like its cashier) and kept before tax.
 */
class MenuEditor
{
    public const MAX_PRICE = 10_000_000;

    private const OPEN = [SubmissionStatus::Held, SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed];

    private ?DishOptions $options = null;

    /** The shared list of choices and a dish's choices against it, read once per request. */
    public function options(): DishOptions
    {
        return $this->options ??= new DishOptions;
    }

    /**
     * options, when sent, is the dish's whole selection from the shared list: [{group_id, values: [{value_id, extra}]}]
     * with local ids and extra prices as the menu shows them. Without it the dish's choices are left alone.
     *
     * @return array{client_ref: string, name: string, description: ?string, menu_category_id: int, price: int, like_item_id?: ?int, options?: array}
     */
    public function validated(Request $request, bool $withLike = false): array
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:300'],
            'menu_category_id' => ['required', 'integer'],
            'price' => ['required', 'integer', 'min:1', 'max:'.self::MAX_PRICE],
            ...($withLike ? ['like_item_id' => ['nullable', 'integer']] : []),
            'options' => ['sometimes', 'array', 'max:20'],
            'options.*.group_id' => ['required', 'integer', 'distinct'],
            'options.*.values' => ['required', 'array', 'min:1', 'max:30'],
            'options.*.values.*.value_id' => ['required', 'integer', 'distinct'],
            'options.*.values.*.extra' => ['required', 'integer', 'min:0', 'max:'.self::MAX_PRICE],
        ], [
            'options.*.values.required' => 'Centang minimal satu isi di setiap pilihan yang dipasang.',
            'options.*.values.min' => 'Centang minimal satu isi di setiap pilihan yang dipasang.',
            'options.*.group_id.distinct' => 'Satu kelompok pilihan terpasang dua kali.',
        ], ['name' => 'nama menu', 'description' => 'deskripsi', 'menu_category_id' => 'kategori', 'price' => 'harga', 'like_item_id' => 'menu contoh',
            'options.*.values.*.extra' => 'harga tambahan']);

        $description = trim(preg_replace('/\s+/u', ' ', (string) ($data['description'] ?? '')));

        return [
            ...$data,
            'name' => trim(preg_replace('/\s+/u', ' ', $data['name'])),
            'description' => $description === '' ? null : $description,
            'menu_category_id' => (int) $data['menu_category_id'],
            'price' => (int) $data['price'],
        ];
    }

    /** Unavailable until reopened, or available again (which also ends "sold out today"). Only in the app. */
    public function unavailable(MenuItem $item, bool $on, ChangedBy $by): string
    {
        $item->update($on
            ? ['unavailable_at' => now(), 'unavailable_by' => $by->staff?->id]
            : ['unavailable_at' => null, 'unavailable_by' => null, 'sold_out_until' => null]);

        return $on ? "{$item->name} kosong sampai dibuka lagi." : "{$item->name} tersedia lagi.";
    }

    /** A new dish, optionally with the choices (and their extra prices) of another dish of the outlet. */
    public function create(Outlet $outlet, array $data, ChangedBy $by): string
    {
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return 'Perubahan ini sudah tercatat.';
        }
        if (! $outlet->odoo_pos_config_id) {
            throw ValidationException::withMessages(['name' => 'Outlet ini belum punya kasir restoran di Odoo.']);
        }
        $category = $this->category($data['menu_category_id']);
        $like = isset($data['like_item_id'])
            ? ($this->items($outlet)->find($data['like_item_id']) ?? throw ValidationException::withMessages(['like_item_id' => 'Menu contoh tidak ditemukan.']))
            : null;
        $this->nameFree($outlet, $data['name']);
        $selection = array_key_exists('options', $data) ? $this->options()->resolve($data['options']) : null;

        $model = $like ?? $this->sample($outlet, $category);
        $taxes = $model?->taxes ?? [];
        $by->record($outlet, SubmissionType::MenuChange, $data['client_ref'], [
            'action' => 'create',
            'name' => $data['name'],
            'category' => $category->name,
            'tax_included' => (bool) $outlet->pos_tax_included,
            'like' => $like ? ['menu_item_id' => $like->id, 'odoo_template_id' => $like->odoo_template_id, 'name' => $like->name] : null,
            'values' => [
                'name' => $data['name'],
                'description' => $data['description'],
                'odoo_pos_category_id' => $category->odoo_pos_category_id,
                ...$this->prices($outlet, $taxes, $data['price']),
                // The product's own taxes: the cashier's fiscal position swaps them at the till only.
                'tax_ids' => array_values(array_map(fn ($t) => (int) $t['id'], $model?->product_taxes ?? $taxes)),
                // The choices picked on the form; without them, the dish it was modelled on lends its own (like).
                ...($selection !== null ? ['options' => $this->options()->payload($selection, $taxes, (bool) $outlet->pos_tax_included)] : []),
            ],
            'summary' => "menu baru {$data['name']}, ".self::rupiah($data['price']),
        ], needsApproval: true);

        return $by->isBackOffice()
            ? "Menu baru {$data['name']} dikirim ke kasir."
            : "Menu baru {$data['name']} menunggu persetujuan back office.";
    }

    /**
     * Name, description, category and choices go to Odoo at once; a new price or extra price needs approval, with the
     * rest of the form.
     */
    public function update(MenuItem $item, array $data, ChangedBy $by): string
    {
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return 'Perubahan ini sudah tercatat.';
        }
        $outlet = $item->outlet;
        $this->notWaiting($item, $by);
        $category = $this->category($data['menu_category_id']);

        $changes = $values = [];
        if ($data['name'] !== $item->name) {
            if (mb_strtolower($data['name']) !== mb_strtolower($item->name)) {
                $this->nameFree($outlet, $data['name']);
            }
            $changes[] = ['field' => 'name', 'label' => 'Nama', 'before' => $item->name, 'after' => $data['name'], 'short' => "nama {$data['name']}"];
            $values['name'] = $data['name'];
        }
        if ($data['description'] !== $item->description) {
            $changes[] = ['field' => 'description', 'label' => 'Deskripsi', 'before' => $item->description ?? '-', 'after' => $data['description'] ?? '-', 'short' => 'deskripsi diubah'];
            $values['description'] = $data['description'];
        }
        if ($category->id !== $item->menu_category_id) {
            $changes[] = ['field' => 'category', 'label' => 'Kategori', 'before' => $item->category?->name ?? '-', 'after' => $category->name, 'short' => "kategori {$category->name}"];
            $values['odoo_pos_category_id'] = $category->odoo_pos_category_id;
        }
        $shown = (int) round((float) $item->display_price);
        $priceChanged = $data['price'] !== $shown;
        if ($priceChanged) {
            $changes[] = ['field' => 'price', 'label' => 'Harga di menu', 'before' => self::rupiah($shown), 'after' => self::rupiah($data['price']),
                'short' => 'harga '.self::rupiah($shown).' → '.self::rupiah($data['price'])];
            $values = [...$values, ...$this->prices($outlet, $item->taxes ?? [], $data['price'])];
        }
        $extrasChanged = false;
        if (array_key_exists('options', $data)) {
            $before = $this->options()->current($item)
                ?? throw ValidationException::withMessages(['options' => "Pilihan {$item->name} belum tersalin dari Odoo. Coba lagi setelah sinkron menu."]);
            $after = $this->options()->resolve($data['options']);
            if ($diff = $this->options()->diff($before, $after)) {
                $taxes = $item->taxes ?? [];
                $payload = $this->options()->payload($after, $taxes, (bool) $outlet->pos_tax_included);
                $changes[] = ['field' => 'options', 'label' => 'Pilihan', 'diff' => $diff,
                    'before' => DishOptions::describe($this->options()->payload($before, $taxes, (bool) $outlet->pos_tax_included)),
                    'after' => DishOptions::describe($payload), 'short' => "pilihan {$diff}"];
                $values['options'] = $payload;
                $extrasChanged = $this->options()->extrasChanged($before, $after);
            }
        }
        if (! $changes) {
            return "{$item->name} tidak berubah.";
        }

        $by->record($outlet, SubmissionType::MenuChange, $data['client_ref'], [
            'action' => 'update',
            'menu_item_id' => $item->id,
            'odoo_template_id' => $item->odoo_template_id,
            'name' => $item->name,
            'tax_included' => (bool) $outlet->pos_tax_included,
            'changes' => array_map(fn ($c) => array_diff_key($c, ['short' => true]), $changes),
            'values' => $values,
            'summary' => "{$item->name}: ".implode(', ', array_column($changes, 'short')),
        ], needsApproval: $priceChanged || $extrasChanged);

        return match (true) {
            ! ($priceChanged || $extrasChanged) || $by->isBackOffice() => "Perubahan {$item->name} dikirim ke kasir.",
            $priceChanged && count($changes) === 1 => "Harga baru {$item->name} menunggu persetujuan back office.",
            $priceChanged && $extrasChanged => "Perubahan {$item->name} menunggu persetujuan back office, karena harga dan harga tambahan pilihannya berubah.",
            $priceChanged => "Perubahan {$item->name} menunggu persetujuan back office, karena harganya ikut berubah.",
            default => "Perubahan {$item->name} menunggu persetujuan back office, karena harga tambahan pilihannya berubah.",
        };
    }

    /** Removing a dish archives it in Odoo: it leaves the cashier and the guest menu. */
    public function archive(MenuItem $item, string $clientRef, ChangedBy $by): string
    {
        if (ChangedBy::sentBefore($clientRef)) {
            return 'Perubahan ini sudah tercatat.';
        }
        $this->notWaiting($item, $by);

        $by->record($item->outlet, SubmissionType::MenuChange, $clientRef, [
            'action' => 'archive',
            'menu_item_id' => $item->id,
            'odoo_template_id' => $item->odoo_template_id,
            'name' => $item->name,
            'summary' => "hapus {$item->name}",
        ], needsApproval: true);

        return $by->isBackOffice() ? "{$item->name} dihapus dari kasir." : "Hapus {$item->name} menunggu persetujuan back office.";
    }

    /** The outlet's dishes on sale: what may be changed, or copied for a new dish. */
    public function items(Outlet $outlet)
    {
        return MenuItem::where('outlet_id', $outlet->id)->where('active', true);
    }

    /** The tenant's POS categories still in use. */
    public function categories(): Collection
    {
        return MenuCategory::where('active', true)->orderBy('sequence')->orderBy('name')->get(['id', 'name', 'station', 'sequence']);
    }

    /** @return Collection<int, SubmissionStatus> the newest open change's status per dish */
    public function openChanges(Outlet $outlet): Collection
    {
        return Submission::where('outlet_id', $outlet->id)->where('type', SubmissionType::MenuChange)
            ->whereIn('status', self::OPEN)
            ->oldest()->get()
            ->filter(fn (Submission $s) => isset($s->payload['menu_item_id']))
            ->mapWithKeys(fn (Submission $s) => [(int) $s->payload['menu_item_id'] => $s->status]);
    }

    /** "ok", "habis" (sold out today) or "kosong" (unavailable until reopened). */
    public static function status(MenuItem $item): string
    {
        return $item->isUnavailable() ? 'kosong' : ($item->isSoldOut() ? 'habis' : 'ok');
    }

    /** A dish's open change in words, for the manager (approval is back office's) or for back office. */
    public static function pending(?SubmissionStatus $status, bool $forBackOffice): ?string
    {
        return match ($status) {
            null, SubmissionStatus::Sent, SubmissionStatus::Rejected => null,
            SubmissionStatus::Held => $forBackOffice ? 'Menunggu persetujuan' : 'Menunggu persetujuan back office',
            SubmissionStatus::Pending, SubmissionStatus::Sending => 'Sedang dikirim ke kasir',
            SubmissionStatus::Failed => $forBackOffice ? 'Gagal dikirim, lihat Perlu perhatian di beranda' : 'Gagal dikirim, back office dicek',
        };
    }

    /** The outlet's menu changes still open, and today's. */
    public function recentChanges(Outlet $outlet): Collection
    {
        return Submission::with(['staffMember:id,name', 'user:id,name'])
            ->where('outlet_id', $outlet->id)->where('type', SubmissionType::MenuChange)
            ->where(fn ($q) => $q->whereIn('status', self::OPEN)
                ->orWhere('updated_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc()))
            ->latest('updated_at')->limit(10)->get()
            ->map(fn (Submission $s) => SubmissionSummary::for($s));
    }

    public static function rupiah(int|float $n): string
    {
        return 'Rp '.number_format((float) $n, 0, ',', '.');
    }

    /** The price before tax (as the cashier's pricelist keeps it) for the price typed as the menu shows it. */
    private function prices(Outlet $outlet, array $taxes, int $shown): array
    {
        return ['price' => Money::clean(SyncMenu::beforeTax($shown, $taxes, (bool) $outlet->pos_tax_included)), 'display_price' => $shown];
    }

    /** A POS category of the tenant, still in use. */
    private function category(int $id): MenuCategory
    {
        return MenuCategory::where('active', true)->find($id) ?? throw ValidationException::withMessages(['menu_category_id' => 'Kategori tidak ditemukan.']);
    }

    /** A dish of the same category, or any of the outlet's, whose taxes a new dish takes. */
    private function sample(Outlet $outlet, MenuCategory $category): ?MenuItem
    {
        return $this->items($outlet)->where('menu_category_id', $category->id)->first() ?? $this->items($outlet)->first();
    }

    private function nameFree(Outlet $outlet, string $name): void
    {
        if ($this->items($outlet)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => "Sudah ada menu {$name}."]);
        }
    }

    /** One decision at a time per dish: a change waiting for back office blocks the next. */
    private function notWaiting(MenuItem $item, ChangedBy $by): void
    {
        if ($this->openChanges($item->outlet)->get($item->id) === SubmissionStatus::Held) {
            throw ValidationException::withMessages(['menu' => $by->isBackOffice()
                ? "{$item->name} masih menunggu persetujuan. Putuskan dulu di Persetujuan."
                : "{$item->name} masih menunggu persetujuan back office."]);
        }
    }
}
