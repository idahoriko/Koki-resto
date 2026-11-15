<?php

namespace App\Http\Controllers;

use App\Models\Submission;
use App\Staff\SubmissionSummary;
use App\Submissions\DecideSubmission;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Back office approval inbox (layout E). */
class ApprovalController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('decide-submissions');

        $held = Submission::with(['outlet:id,name', 'staffMember:id,name'])
            ->where('status', SubmissionStatus::Held)
            ->oldest()
            ->get();

        $weekWaste = $this->weekWasteByOutlet($held->pluck('outlet_id')->unique());

        return Inertia::render('approvals/Index', [
            'items' => $held->map(fn (Submission $s) => $this->present($s, $weekWaste[$s->outlet_id] ?? 0))->values(),
            'threshold' => config('odoo.waste_approval_threshold'),
        ]);
    }

    public function approve(Request $request, Submission $submission, DecideSubmission $decide): RedirectResponse
    {
        Gate::authorize('decide-submissions');

        $changes = [];
        if ($submission->type === SubmissionType::PurchaseRequest) {
            // TODO F2: choose from a synced supplier list and validate it per tenant instead of a raw Odoo id.
            $changes = $request->validate(
                ['odoo_partner_id' => ['required', 'integer', 'min:1']],
                ['odoo_partner_id.required' => 'Pilih supplier sebelum menyetujui permintaan barang.'],
            );
            $changes['odoo_partner_id'] = (int) $changes['odoo_partner_id'];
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

    private function present(Submission $s, int $outletWeekWaste): array
    {
        $p = $s->payload;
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
                $lines->count().' item',
                null,
                $lines->map(fn ($l) => [$l['product_name'] ?? "Produk #{$l['odoo_product_id']}", trim($qty($l['quantity']).' '.($l['uom'] ?? ''))])->all(),
            ],
            SubmissionType::Receipt => ['Terima barang', null, []],
        };

        return [
            'id' => $s->id,
            'type' => $s->type->value,
            'type_label' => match ($s->type) {
                SubmissionType::Waste => 'Waste',
                SubmissionType::PurchaseRequest => 'Minta barang',
                SubmissionType::StockCount => 'Hitung stok',
                SubmissionType::Receipt => 'Terima barang',
            },
            'title' => $title,
            'value' => $value,
            'over_threshold' => $s->type === SubmissionType::Waste && $value > $threshold,
            'note' => $p['note'] ?? null,
            'outlet' => $s->outlet?->name,
            'who' => $s->staffMember?->name ?? 'Back office',
            'at' => $s->created_at->timezone(config('app.display_timezone'))->translatedFormat('j M, H.i'),
            'facts' => $facts,
            'needs_supplier' => $s->type === SubmissionType::PurchaseRequest,
            // A count is approved against Odoo's stock at count time, read by SnapshotStockCount.
            'ready' => $s->type !== SubmissionType::StockCount || isset($p['snapshot_at']),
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

    /** Waste value per outlet since Monday, excluding rejected inputs. Computed on the server from stored values. */
    private function weekWasteByOutlet(Collection $outletIds): array
    {
        return Submission::where('type', SubmissionType::Waste)
            ->whereIn('outlet_id', $outletIds)
            ->where('status', '!=', SubmissionStatus::Rejected)
            ->where('created_at', '>=', now(config('app.display_timezone'))->startOfWeek()->utc())
            ->get(['outlet_id', 'payload'])
            ->groupBy('outlet_id')
            ->map(fn ($rows) => (int) $rows->sum(fn ($r) => $r->payload['estimated_value'] ?? 0))
            ->all();
    }

    private static function rupiah(int $n): string
    {
        return ($n < 0 ? '−Rp ' : 'Rp ').number_format(abs($n), 0, ',', '.');
    }
}
