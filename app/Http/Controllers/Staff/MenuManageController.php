<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ManagesOutlet;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Submission;
use App\Odoo\Sync\SyncMenu;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Kelola menu" for the outlet's manager (staff role lead). Odoo stays the record of the menu (the cashier bills
 * from it), so changes reach it as menu_change Submissions written by MenuChangeWriter:
 * - "kosong" (unavailable until reopened) is the app's own, at once;
 * - a new name, description or category goes to Odoo at once;
 * - a new dish, a new price, and removing a dish wait for back office approval (/persetujuan) first.
 * Prices are typed as the outlet's menu shows them (with or without tax, like its cashier) and kept before tax.
 */
class MenuManageController extends Controller
{
    use ManagesOutlet;

    public const MAX_PRICE = 10_000_000;

    private const STATUS_LABELS = [
        'held' => 'Menunggu persetujuan back office',
        'pending' => 'Sedang dikirim ke kasir',
        'sending' => 'Sedang dikirim ke kasir',
        'failed' => 'Gagal dikirim, back office dicek',
    ];

    public function index(Request $request): Response
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $items = MenuItem::where('outlet_id', $outlet->id)->where('active', true)->orderBy('sequence')->orderBy('id')->get()->groupBy('menu_category_id');
        $open = $this->openChanges($outlet);
        $categories = MenuCategory::where('active', true)->orderBy('sequence')->orderBy('name')->get(['id', 'name']);

        return Inertia::render('staf/KelolaMenu', [
            'outlet' => $outlet->name,
            'staff' => $staff->name,
            'ready' => (bool) $outlet->odoo_pos_config_id,
            'taxIncluded' => (bool) $outlet->pos_tax_included,
            'maxPrice' => self::MAX_PRICE,
            'choices' => $categories->map->only('id', 'name')->values(),
            'categories' => $categories->filter(fn (MenuCategory $c) => $items->has($c->id))->map(fn (MenuCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'items' => $items[$c->id]->map(fn (MenuItem $i) => $this->present($i, $open))->values(),
            ])->values(),
            'changes' => Submission::with('staffMember:id,name')
                ->where('outlet_id', $outlet->id)->where('type', SubmissionType::MenuChange)
                ->where(fn ($q) => $q->whereIn('status', [SubmissionStatus::Held, SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed])
                    ->orWhere('updated_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc()))
                ->latest('updated_at')->limit(10)->get()
                ->map(fn (Submission $s) => SubmissionSummary::for($s)),
        ]);
    }

    /** Unavailable until reopened, or available again (which also ends "sold out today"). Only in the app. */
    public function unavailable(Request $request, int $item): RedirectResponse
    {
        $staff = $this->manager($request);
        $item = $this->find($request, $item);
        $on = $request->validate(['kosong' => ['required', 'boolean']])['kosong'];

        $item->update($on
            ? ['unavailable_at' => now(), 'unavailable_by' => $staff->id]
            : ['unavailable_at' => null, 'unavailable_by' => null, 'sold_out_until' => null]);

        return back()->with('notice', $on ? "{$item->name} kosong sampai dibuka lagi." : "{$item->name} tersedia lagi.");
    }

    /** A new dish, held for back office; optionally with the choices (and their extra prices) of another dish. */
    public function store(Request $request): RedirectResponse
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $data = $this->validated($request, ['like_item_id' => ['nullable', 'integer']]);
        if ($this->sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        if (! $outlet->odoo_pos_config_id) {
            throw ValidationException::withMessages(['name' => 'Outlet ini belum punya kasir restoran di Odoo.']);
        }
        $category = $this->category($data['menu_category_id']);
        $like = isset($data['like_item_id'])
            ? (MenuItem::where('outlet_id', $outlet->id)->where('active', true)->find($data['like_item_id'])
                ?? throw ValidationException::withMessages(['like_item_id' => 'Menu contoh tidak ditemukan.']))
            : null;
        $this->nameFree($outlet, $data['name']);

        $taxes = ($like ?? $this->sample($outlet, $category))?->taxes ?? [];
        $this->queue($request, $staff, SubmissionType::MenuChange, $data['client_ref'], [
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
                'tax_ids' => array_values(array_map(fn ($t) => (int) $t['id'], $taxes)),
            ],
            'summary' => "menu baru {$data['name']}, ".self::rupiah($data['price']),
        ], held: true);

        return back()->with('notice', "Menu baru {$data['name']} menunggu persetujuan back office.");
    }

    /** Name, description and category go to Odoo at once; a new price waits for back office, with the rest. */
    public function update(Request $request, int $item): RedirectResponse
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $item = $this->find($request, $item);
        $data = $this->validated($request);
        if ($this->sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        $this->notWaiting($outlet, $item);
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
        if (! $changes) {
            return back()->with('notice', "{$item->name} tidak berubah.");
        }

        $this->queue($request, $staff, SubmissionType::MenuChange, $data['client_ref'], [
            'action' => 'update',
            'menu_item_id' => $item->id,
            'odoo_template_id' => $item->odoo_template_id,
            'name' => $item->name,
            'tax_included' => (bool) $outlet->pos_tax_included,
            'changes' => array_map(fn ($c) => array_diff_key($c, ['short' => true]), $changes),
            'values' => $values,
            'summary' => "{$item->name}: ".implode(', ', array_column($changes, 'short')),
        ], held: $priceChanged);

        return back()->with('notice', match (true) {
            ! $priceChanged => "Perubahan {$item->name} dikirim ke kasir.",
            count($changes) === 1 => "Harga baru {$item->name} menunggu persetujuan back office.",
            default => "Perubahan {$item->name} menunggu persetujuan back office, karena harganya ikut berubah.",
        });
    }

    /** Removing a dish archives it in Odoo once back office approves: it leaves the cashier and the guest menu. */
    public function archive(Request $request, int $item): RedirectResponse
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $item = $this->find($request, $item);
        $ref = $request->validate(['client_ref' => ['required', 'uuid']])['client_ref'];
        if ($this->sentBefore($ref)) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        $this->notWaiting($outlet, $item);

        $this->queue($request, $staff, SubmissionType::MenuChange, $ref, [
            'action' => 'archive',
            'menu_item_id' => $item->id,
            'odoo_template_id' => $item->odoo_template_id,
            'name' => $item->name,
            'summary' => "hapus {$item->name}",
        ], held: true);

        return back()->with('notice', "Hapus {$item->name} menunggu persetujuan back office.");
    }

    public static function rupiah(int|float $n): string
    {
        return 'Rp '.number_format((float) $n, 0, ',', '.');
    }

    /** @return array{client_ref: string, name: string, description: ?string, menu_category_id: int, price: int} */
    private function validated(Request $request, array $more = []): array
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:300'],
            'menu_category_id' => ['required', 'integer'],
            'price' => ['required', 'integer', 'min:1', 'max:'.self::MAX_PRICE],
            ...$more,
        ], [], ['name' => 'nama menu', 'description' => 'deskripsi', 'menu_category_id' => 'kategori', 'price' => 'harga', 'like_item_id' => 'menu contoh']);

        $description = trim(preg_replace('/\s+/u', ' ', (string) ($data['description'] ?? '')));

        return [
            ...$data,
            'name' => trim(preg_replace('/\s+/u', ' ', $data['name'])),
            'description' => $description === '' ? null : $description,
            'menu_category_id' => (int) $data['menu_category_id'],
            'price' => (int) $data['price'],
        ];
    }

    /** The price before tax (as the cashier's pricelist keeps it) for the price typed as the menu shows it. */
    private function prices(Outlet $outlet, array $taxes, int $shown): array
    {
        return ['price' => Money::clean(SyncMenu::beforeTax($shown, $taxes, (bool) $outlet->pos_tax_included)), 'display_price' => $shown];
    }

    private function find(Request $request, int $id): MenuItem
    {
        return MenuItem::where('outlet_id', $request->attributes->get('device')->outlet_id)->where('active', true)->findOrFail($id);
    }

    /** A POS category of the tenant, still in use. */
    private function category(int $id): MenuCategory
    {
        return MenuCategory::where('active', true)->find($id) ?? throw ValidationException::withMessages(['menu_category_id' => 'Kategori tidak ditemukan.']);
    }

    /** A dish of the same category, or any of the outlet's, whose taxes a new dish takes. */
    private function sample(Outlet $outlet, MenuCategory $category): ?MenuItem
    {
        $items = MenuItem::where('outlet_id', $outlet->id)->where('active', true);

        return (clone $items)->where('menu_category_id', $category->id)->first() ?? $items->first();
    }

    private function nameFree(Outlet $outlet, string $name): void
    {
        $taken = MenuItem::where('outlet_id', $outlet->id)->where('active', true)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => "Sudah ada menu {$name}."]);
        }
    }

    /** One decision at a time per dish: a change waiting for back office blocks the next. */
    private function notWaiting(Outlet $outlet, MenuItem $item): void
    {
        if ($this->openChanges($outlet)->get($item->id) === SubmissionStatus::Held) {
            throw ValidationException::withMessages(['menu' => "{$item->name} masih menunggu persetujuan back office."]);
        }
    }

    /** @return Collection<int, SubmissionStatus> the newest open change's status per dish */
    private function openChanges(Outlet $outlet): Collection
    {
        return Submission::where('outlet_id', $outlet->id)->where('type', SubmissionType::MenuChange)
            ->whereIn('status', [SubmissionStatus::Held, SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed])
            ->oldest()->get()
            ->filter(fn (Submission $s) => isset($s->payload['menu_item_id']))
            ->mapWithKeys(fn (Submission $s) => [(int) $s->payload['menu_item_id'] => $s->status]);
    }

    private function present(MenuItem $item, Collection $open): array
    {
        $status = $open->get($item->id);

        return [
            'id' => $item->id,
            'name' => $item->name,
            'description' => $item->description,
            'category_id' => $item->menu_category_id,
            'price' => Money::clean($item->display_price),
            'status' => $item->isUnavailable() ? 'kosong' : ($item->isSoldOut() ? 'habis' : 'ok'),
            'options' => array_column($item->options ?? [], 'name'),
            'pending' => $status ? self::STATUS_LABELS[$status->value] : null,
        ];
    }
}
