<?php

namespace App\Http\Controllers;

use App\Models\MenuItem;
use App\Models\OptionGroup;
use App\Models\OptionValue;
use App\Models\Outlet;
use App\Models\Submission;
use App\Ordering\ChangedBy;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office: the shared list of choices for dishes (doneness, sauce, quick notes), copied from Odoo's no-variant
 * attributes (SyncMenu). Anyone in back office sees it; back office (gate manage-menu) adds groups and values, renames
 * them and puts values in order. Each change is an option_change Submission written by OptionLibraryWriter at once.
 * The list is shared by every outlet and brand, so a rename or a new order shows on every dish that offers the value;
 * which values a dish offers, and their extra prices, are set on the dish (MenuEditor).
 *
 * Renames and orders show here at once; new groups and values appear once the menu sync copies them back from Odoo.
 */
class MenuOptionController extends Controller
{
    private const OPEN = [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed];

    private const MAX_VALUES = 30;

    public function index(Request $request): Response
    {
        $uses = MenuItem::where('active', true)->get(['id', 'options'])
            ->flatMap(fn (MenuItem $i) => array_unique(array_map(fn ($o) => (int) $o['attribute_id'], $i->options ?? [])))
            ->countBy();

        return Inertia::render('menu/Pilihan', [
            'groups' => $this->groups()->map(fn (OptionGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'multi' => $g->multi,
                'dishes' => $uses[$g->odoo_attribute_id] ?? 0,
                'values' => $g->values->map(fn (OptionValue $v) => ['id' => $v->id, 'name' => $v->name])->all(),
            ])->values(),
            'outlet' => $request->integer('outlet') ?: null,
            'maxValues' => self::MAX_VALUES,
            'canManage' => Gate::allows('manage-menu'),
            'changes' => $this->recentChanges(),
        ]);
    }

    /** A new group with its values, one per line. "Pick one" or "any number" is set here, once. */
    public function store(Request $request): RedirectResponse
    {
        $by = $this->changedBy($request);
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:60'],
            'multi' => ['required', 'boolean'],
            'values' => ['required', 'string', 'max:3000'],
        ], [], ['name' => 'nama kelompok', 'multi' => 'jenis', 'values' => 'isi']);
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }

        $name = self::clean($data['name']);
        $values = $this->lines($data['values']);
        $this->groupNameFree($name);

        $by->record($this->outlet($request), SubmissionType::OptionChange, $data['client_ref'], [
            'action' => 'group_create',
            'name' => $name,
            'multi' => (bool) $data['multi'],
            'values' => $values,
            'summary' => "kelompok baru {$name} (".implode(', ', $values).')',
        ]);

        return back()->with('notice', "Kelompok {$name} dikirim ke Odoo. Sebentar lagi bisa dipasang di menu.");
    }

    public function rename(Request $request, OptionGroup $optionGroup): RedirectResponse
    {
        $by = $this->changedBy($request);
        $group = $this->inUse($optionGroup);
        $data = $this->named($request, 'nama kelompok');
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        $from = $group->name;
        if ($data['name'] === $from) {
            return back()->with('notice', "{$from} tidak berubah.");
        }
        $this->groupNameFree($data['name'], $group);

        $by->record($this->outlet($request), SubmissionType::OptionChange, $data['client_ref'], [
            'action' => 'group_rename',
            'odoo_attribute_id' => $group->odoo_attribute_id,
            'from' => $from,
            'name' => $data['name'],
            'summary' => "{$from} → {$data['name']}",
        ]);
        $group->update(['name' => $data['name']]);

        return back()->with('notice', "{$from} menjadi {$data['name']} di semua menu.");
    }

    /** A value at the end of the group. */
    public function addValue(Request $request, OptionGroup $optionGroup): RedirectResponse
    {
        $by = $this->changedBy($request);
        $group = $this->inUse($optionGroup);
        $data = $this->named($request, 'nama isi');
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        if ($group->values()->count() >= self::MAX_VALUES) {
            throw ValidationException::withMessages(['name' => "{$group->name} sudah berisi ".self::MAX_VALUES.' pilihan.']);
        }
        $this->valueNameFree($group, $data['name']);

        $by->record($this->outlet($request), SubmissionType::OptionChange, $data['client_ref'], [
            'action' => 'value_create',
            'odoo_attribute_id' => $group->odoo_attribute_id,
            'group' => $group->name,
            'name' => $data['name'],
            'summary' => "{$group->name} + {$data['name']}",
        ]);

        return back()->with('notice', "{$data['name']} ditambahkan ke {$group->name}.");
    }

    public function renameValue(Request $request, OptionValue $optionValue): RedirectResponse
    {
        $by = $this->changedBy($request);
        abort_unless($optionValue->active, 404);
        $group = $this->inUse($optionValue->group()->firstOrFail());
        $data = $this->named($request, 'nama isi');
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        $from = $optionValue->name;
        if ($data['name'] === $from) {
            return back()->with('notice', "{$from} tidak berubah.");
        }
        $this->valueNameFree($group, $data['name'], $optionValue);

        $by->record($this->outlet($request), SubmissionType::OptionChange, $data['client_ref'], [
            'action' => 'value_rename',
            'odoo_attribute_id' => $group->odoo_attribute_id,
            'odoo_value_id' => $optionValue->odoo_value_id,
            'group' => $group->name,
            'from' => $from,
            'name' => $data['name'],
            'summary' => "{$group->name}: {$from} → {$data['name']}",
        ]);
        $optionValue->update(['name' => $data['name']]);

        return back()->with('notice', "{$from} menjadi {$data['name']} di semua menu.");
    }

    /** The order of all the group's values, as guests see them on every dish. */
    public function reorder(Request $request, OptionGroup $optionGroup): RedirectResponse
    {
        $by = $this->changedBy($request);
        $group = $this->inUse($optionGroup);
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'value_ids' => ['required', 'array', 'min:1'],
            'value_ids.*' => ['required', 'integer', 'distinct'],
        ], [], ['value_ids' => 'urutan']);
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }

        // Only the group's own values (a scoped query), each once.
        $values = $group->values()->get()->keyBy('id');
        $ids = array_map('intval', $data['value_ids']);
        if (count($ids) !== $values->count() || array_diff($ids, $values->keys()->all()) !== []) {
            throw ValidationException::withMessages(['value_ids' => "Urutan harus memuat semua isi {$group->name}. Muat ulang halaman lalu coba lagi."]);
        }
        $ordered = array_map(fn (int $id) => $values[$id], $ids);

        $by->record($this->outlet($request), SubmissionType::OptionChange, $data['client_ref'], [
            'action' => 'reorder',
            'odoo_attribute_id' => $group->odoo_attribute_id,
            'group' => $group->name,
            'odoo_value_ids' => array_map(fn (OptionValue $v) => $v->odoo_value_id, $ordered),
            'summary' => "urutan {$group->name}: ".implode(', ', array_map(fn (OptionValue $v) => $v->name, $ordered)),
        ]);
        foreach ($ordered as $i => $value) {
            $value->update(['sequence' => $i + 1]);
        }

        return back()->with('notice', "Urutan {$group->name} disimpan.");
    }

    /** @return Collection<int, OptionGroup> the tenant's groups in use, with their values, in the list's order */
    private function groups(): Collection
    {
        return OptionGroup::where('active', true)->with('values')->orderBy('sequence')->orderBy('id')->get();
    }

    private function recentChanges(): Collection
    {
        return Submission::with(['staffMember:id,name', 'user:id,name'])
            ->where('type', SubmissionType::OptionChange)
            ->where(fn ($q) => $q->whereIn('status', self::OPEN)
                ->orWhere('updated_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc()))
            ->latest('updated_at')->limit(10)->get()
            ->map(fn (Submission $s) => SubmissionSummary::for($s));
    }

    private function changedBy(Request $request): ChangedBy
    {
        Gate::authorize('manage-menu');

        return ChangedBy::backOffice($request->user());
    }

    /**
     * The outlet a change is recorded under (a Submission belongs to an outlet; Odoo's list of choices has no company):
     * the one picked on the Menu page, else the first with a restaurant cashier.
     */
    private function outlet(Request $request): Outlet
    {
        return MenuController::pick(Outlet::orderBy('name')->get(), $request)
            ?? throw ValidationException::withMessages(['name' => 'Belum ada outlet.']);
    }

    private function inUse(OptionGroup $group): OptionGroup
    {
        abort_unless($group->active, 404);

        return $group;
    }

    /** @return array{client_ref: string, name: string} */
    private function named(Request $request, string $label): array
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:60'],
        ], [], ['name' => $label]);

        return [...$data, 'name' => self::clean($data['name'])];
    }

    /** @return list<string> the values typed one per line, without blanks or repeats */
    private function lines(string $text): array
    {
        $values = collect(preg_split('/\R/u', $text))->map(fn ($l) => self::clean($l))->filter()
            ->unique(fn ($l) => mb_strtolower($l))->values();

        $error = match (true) {
            $values->isEmpty() => 'Isi minimal satu pilihan, satu per baris.',
            $values->count() > self::MAX_VALUES => 'Paling banyak '.self::MAX_VALUES.' pilihan per kelompok.',
            $values->contains(fn ($l) => mb_strlen($l) > 60) => 'Setiap pilihan paling panjang 60 huruf.',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['values' => $error]);
        }

        return $values->all();
    }

    /** No other group in use, or one on its way to Odoo, has this name (case aside). */
    private function groupNameFree(string $name, ?OptionGroup $except = null): void
    {
        $lower = mb_strtolower($name);
        $taken = OptionGroup::where('active', true)->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->get(['id', 'name'])->contains(fn (OptionGroup $g) => mb_strtolower($g->name) === $lower);
        if ($taken || $this->open(['group_create', 'group_rename'])->contains(fn (array $p) => mb_strtolower($p['name']) === $lower)) {
            throw ValidationException::withMessages(['name' => "Sudah ada kelompok {$name}."]);
        }
    }

    /** No other value of the group, or one on its way to Odoo, has this name (case aside): Odoo keeps them unique. */
    private function valueNameFree(OptionGroup $group, string $name, ?OptionValue $except = null): void
    {
        $lower = mb_strtolower($name);
        $taken = $group->values()->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->get(['id', 'name'])->contains(fn (OptionValue $v) => mb_strtolower($v->name) === $lower);
        $sending = $this->open(['value_create', 'value_rename'])
            ->contains(fn (array $p) => (int) $p['odoo_attribute_id'] === $group->odoo_attribute_id && mb_strtolower($p['name']) === $lower);
        if ($taken || $sending) {
            throw ValidationException::withMessages(['name' => "{$group->name} sudah punya {$name}."]);
        }
    }

    /** @return Collection<int, array> payloads of list changes not yet in Odoo */
    private function open(array $actions): Collection
    {
        return Submission::where('type', SubmissionType::OptionChange)->whereIn('status', self::OPEN)->get(['id', 'payload'])
            ->map->payload->filter(fn (array $p) => in_array($p['action'] ?? null, $actions, true))->values();
    }

    private static function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
