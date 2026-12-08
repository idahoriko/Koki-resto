<?php

namespace App\Http\Controllers;

use App\BackOffice\OutletOverview;
use App\Models\Submission;
use App\Models\Supplier;
use App\Ordering\DishOptions;
use App\Staff\SubmissionSummary;
use App\Submissions\DecideSubmission;
use App\Submissions\StockCountBaseline;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Back office approval inbox (layout E). */
class ApprovalController extends Controller
{
    public function __construct(private StockCountBaseline $baseline) {}

    public function index(OutletOverview $overview): Response
    {
        Gate::authorize('decide-submissions');

        $held = Submission::with(['outlet:id,name,odoo_company_id', 'staffMember:id,name'])
            ->where('status', SubmissionStatus::Held)
            ->oldest()
            ->get();

        // Waste recorded since Monday (WIB), the same figure as on the back office home.
        $weekWaste = $overview->wasteSince($held->pluck('outlet_id')->unique(), $overview->startOfWeek());
        $suppliers = $held->contains('type', SubmissionType::PurchaseRequest) ? Supplier::orderBy('name')->get() : collect();

        return Inertia::render('approvals/Index', [
            'items' => $held->map(fn (Submission $s) => $this->present($s, $weekWaste[$s->outlet_id] ?? 0, $suppliers))->values(),
            'threshold' => config('odoo.waste_approval_threshold'),
        ]);
    }

    public function approve(Request $request, Submission $submission, DecideSubmission $decide): RedirectResponse
    {
        Gate::authorize('decide-submissions');

        $changes = [];
        // Named on the note the menu change leaves on the Odoo product.
        if ($submission->type === SubmissionType::MenuChange) {
            $changes = ['approved_by' => $request->user()->name];
        }
        if ($submission->type === SubmissionType::PurchaseRequest) {
            $supplier = $this->supplierFor($request, $submission);
            $changes = ['odoo_partner_id' => $supplier->odoo_partner_id, 'supplier_name' => $supplier->name];
        }

        $decide->approve($submission, $request->user(), $changes);

        return back()->with('notice', 'Disetujui. Sedang dicatat di Odoo.');
    }

    public function reject(Request $request, Submission $submission, DecideSubmission $decide): RedirectResponse
    {
        Gate::authorize('decide-submissions');

        $data = $request->validate(
            ['note' => ['required', 'string', 'max:500']],
            ['note.required' => 'Tulis alasan penolakan agar staf tahu apa yang harus diperbaiki.'],
        );

        $decide->reject($submission, $request->user(), $data['note']);

        return back()->with('notice', 'Ditolak. Staf akan melihat alasannya.');
    }

    /** The photo staff took for an input (waste), from private storage. Route binding keeps it to this tenant. */
    public function photo(Submission $submission): StreamedResponse
    {
        Gate::authorize('decide-submissions');

        $path = $submission->payload['photo_path'] ?? null;
        $disk = Storage::disk(config('staff.photo_disk'));
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    /** The chosen supplier, from this tenant's synced list and open to the outlet's Odoo company. */
    private function supplierFor(Request $request, Submission $submission): Supplier
    {
        $id = $request->validate(
            ['odoo_partner_id' => ['required', 'integer']],
            ['odoo_partner_id.*' => 'Pilih supplier sebelum menyetujui permintaan barang.'],
        )['odoo_partner_id'];

        $supplier = Supplier::where('odoo_partner_id', $id)->first();
        if (! $supplier?->availableTo($submission->outlet)) {
            throw ValidationException::withMessages(['odoo_partner_id' => "Supplier ini tidak tersedia untuk {$submission->outlet->name} di Odoo."]);
        }

        return $supplier;
    }

    private function present(Submission $s, int $outletWeekWaste, Collection $suppliers): array
    {
        $p = $s->payload;
        // A count is shown as it will be applied: on Odoo with every input recorded before it (StockCountBaseline).
        $blockedBy = [];
        if ($s->type === SubmissionType::StockCount && isset($p['snapshot_at'])) {
            $blockedBy = $this->baseline->blockerLabels($s);
            $p = $this->baseline->rebased($s);
        }
        $threshold = config('odoo.waste_approval_threshold');
        $qty = fn ($v) => SubmissionSummary::qty($v ?? 0);
        $lines = collect($p['lines'] ?? []);

        [$title, $value, $facts] = match ($s->type) {
            SubmissionType::Waste => [
                trim(($p['product_name'] ?? 'Bahan').' '.$qty($p['quantity']).' '.($p['uom'] ?? '')),
                (int) ($p['estimated_value'] ?? 0),
                [
                    ['Jumlah', trim($qty($p['quantity']).' '.($p['uom'] ?? ''))],
                    ['Nilai', self::rupiah((int) ($p['estimated_value'] ?? 0))],
                    ['Alasan', $p['reason'] ?? '-'],
                    ['Waste outlet minggu ini', self::rupiah($outletWeekWaste)],
                ],
            ],
            SubmissionType::StockCount => [
                $lines->count().' barang'.(isset($p['snapshot_at']) ? ' · '.$lines->where('difference', '!=', 0)->count().' selisih' : ''),
                isset($p['snapshot_at']) ? (int) $p['total_value_difference'] : null,
                isset($p['snapshot_at']) ? [
                    ['Barang dihitung', (string) $lines->count()],
                    ['Selisih di atas '.SubmissionSummary::qty(config('odoo.count_flag_percent')).'%', $p['flagged'].' barang'],
                    ['Nilai selisih', self::rupiah((int) $p['total_value_difference'])],
                    ['Stok Odoo dibaca', Carbon::parse($p['snapshot_at'])->timezone(config('app.display_timezone'))->translatedFormat('j M, H.i')],
                ] : [['Barang dihitung', (string) $lines->count()], ['Stok Odoo', 'Sedang dibaca…']],
            ],
            SubmissionType::PurchaseRequest => [
                $lines->count().' barang'.(isset($p['needed_by']) ? ' · untuk '.SubmissionSummary::day($p['needed_by']) : ''),
                isset($p['estimated_value']) ? (int) $p['estimated_value'] : null,
                array_values(array_filter([
                    isset($p['needed_by']) ? ['Dibutuhkan', SubmissionSummary::day($p['needed_by'], 'l, j F Y')] : null,
                    ['Barang', (string) $lines->count()],
                    isset($p['estimated_value']) ? ['Perkiraan nilai', self::rupiah((int) $p['estimated_value'])] : null,
                ])),
            ],
            SubmissionType::MenuChange => $this->menuChange($p, $s),
            // Held only when recorded before an approved count (RecordSubmission).
            SubmissionType::Receipt => [
                'Penerimaan '.($p['origin'] ?? $p['picking_name'] ?? ''),
                null,
                array_values(array_filter([
                    ['Supplier', $p['supplier'] ?? '-'],
                    ['Barang', (string) $lines->count()],
                    ! empty($p['differences']) ? ['Beda dari pesanan', $p['differences'].' barang'] : null,
                ])),
            ],
        };

        return [
            'id' => $s->id,
            'type' => $s->type->value,
            'type_label' => match ($s->type) {
                SubmissionType::Waste => 'Waste',
                SubmissionType::PurchaseRequest => 'Minta barang',
                SubmissionType::StockCount => 'Hitung stok',
                SubmissionType::Receipt => 'Terima barang',
                SubmissionType::MenuChange => 'Menu',
            },
            'title' => $title,
            'value' => $value,
            'over_threshold' => $s->type === SubmissionType::Waste && $value > $threshold,
            'note' => $p['note'] ?? null,
            'photo_url' => isset($p['photo_path']) ? route('approvals.photo', $s->id) : null,
            'outlet' => $s->outlet?->name,
            'who' => $s->staffMember?->name ?? 'Back office',
            // When staff recorded it, and when it arrived if it waited on the device without signal.
            'at' => $s->recorded_at->timezone(config('app.display_timezone'))->translatedFormat('j M, H.i'),
            'arrived' => $s->created_at->diffInMinutes($s->recorded_at, true) > 5
                ? $s->created_at->timezone(config('app.display_timezone'))->translatedFormat('j M, H.i')
                : null,
            'before_count' => $p['before_count'] ?? null,
            'facts' => $facts,
            'needs_supplier' => $s->type === SubmissionType::PurchaseRequest,
            'suppliers' => $s->type === SubmissionType::PurchaseRequest
                ? $suppliers->filter->availableTo($s->outlet)->map(fn (Supplier $x) => ['id' => $x->odoo_partner_id, 'name' => $x->name])->values()->all()
                : null,
            'request_lines' => $s->type === SubmissionType::PurchaseRequest ? $lines->map(fn ($l) => [
                'product' => $l['product_name'],
                'quantity' => $l['quantity'],
                'uom' => $l['uom'],
                'value' => $l['estimated_value'] ?? null,
            ])->all() : null,
            // A count is approved against Odoo's stock at count time, read by SnapshotStockCount, once every input
            // recorded before it is settled.
            'ready' => $s->type !== SubmissionType::StockCount || (isset($p['snapshot_at']) && ! $blockedBy),
            'blocked_by' => $blockedBy,
            'count_adjustments' => $p['adjustments'] ?? [],
            'count_lines' => $s->type === SubmissionType::StockCount ? $lines->map(fn ($l) => [
                'product' => $l['product_name'],
                'uom' => $l['uom'],
                'system' => $l['system_qty'] ?? null,
                'counted' => $l['counted'],
                'difference' => $l['difference'] ?? null,
                'value' => $l['value_difference'] ?? null,
                'percent' => $l['percent'] ?? null,
                'flagged' => $l['flagged'] ?? false,
            ])->sortByDesc(fn ($l) => abs($l['value'] ?? 0))->values()->all() : null,
        ];
    }

    /**
     * A menu change from the outlet's manager (Staff\MenuManageController): what changes, at which price as the menu
     * shows it, and who asked.
     *
     * @return array{0: string, 1: null, 2: list<array{0: string, 1: string}>}
     */
    private function menuChange(array $p, Submission $s): array
    {
        $shown = ['Harga tampil', ($p['tax_included'] ?? false) ? 'termasuk pajak' : 'sebelum pajak'];
        $asked = ['Diminta', $s->staffMember?->name ?? $p['requested_by'] ?? '-'];

        return match ($p['action']) {
            'create' => ['Menu baru · '.$p['name'], null, [
                ['Kategori', $p['category'] ?? '-'],
                ['Harga di menu', self::rupiah((int) ($p['values']['display_price'] ?? 0))],
                $shown,
                ['Pilihan', match (true) {
                    isset($p['values']['options']) => DishOptions::describe($p['values']['options']),
                    isset($p['like']['name']) => 'sama seperti '.$p['like']['name'],
                    default => 'tanpa pilihan',
                }],
                ['Deskripsi', $p['values']['description'] ?? '-'],
                $asked,
            ]],
            'archive' => ['Hapus menu · '.$p['name'], null, [
                ['Akibat', 'Diarsipkan di Odoo: hilang dari kasir dan halaman tamu'],
                $asked,
            ]],
            default => [
                (count($p['changes'] ?? []) === 1 && ($p['changes'][0]['field'] ?? null) === 'price' ? 'Harga ' : 'Ubah ').$p['name'],
                null,
                [
                    // Choices in a few words: "Ukuran Reguler +Rp 23.000 → +Rp 25.000".
                    ...array_map(fn ($c) => [$c['label'], $c['diff'] ?? "{$c['before']} → {$c['after']}"], $p['changes'] ?? []),
                    ...(isset($p['values']['price']) ? [$shown] : []),
                    $asked,
                ],
            ],
        };
    }

    private static function rupiah(int $n): string
    {
        return ($n < 0 ? '−Rp ' : 'Rp ').number_format(abs($n), 0, ',', '.');
    }
}
