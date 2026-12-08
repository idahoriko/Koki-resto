<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\GuestOrder;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Back office list of the tenant's guests for CRM (from QR orders and the service station), searchable by name or
 * number, with confirmed visits and spending, and a CSV for the marketing team. "Mau promo" filters guests who
 * agreed to hear about promotions; only they may be contacted for marketing.
 */
class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('decide-submissions');
        $tz = config('app.display_timezone');
        $customers = $this->query($request)->paginate(50)->withQueryString();

        return Inertia::render('pelanggan/Index', [
            'search' => (string) $request->query('cari', ''),
            'promo' => $request->boolean('promo'),
            'total' => Customer::count(),
            'consenting' => Customer::whereNotNull('marketing_consent_at')->count(),
            'customers' => $customers->through(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => Customer::readablePhone($c->phone),
                'age_group' => Customer::AGE_GROUPS[$c->age_group] ?? null,
                'gender' => Customer::GENDERS[$c->gender] ?? null,
                'type' => Customer::TYPES[$c->customer_type] ?? null,
                'notes' => $c->notes,
                'promo' => $c->marketing_consent_at !== null,
                'visits' => (int) $c->visits,
                'spent' => Money::clean((float) $c->spent),
                'outlet' => $c->firstOutlet?->name,
                'last' => $c->last_order_at?->timezone($tz)->format('d/m/Y'),
            ]),
        ]);
    }

    public function download(Request $request): StreamedResponse
    {
        Gate::authorize('decide-submissions');
        $rows = $this->query($request)->get();
        $tz = config('app.display_timezone');

        return response()->streamDownload(function () use ($rows, $tz) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Nama', 'Nomor HP', 'Usia', 'Jenis kelamin', 'Jenis tamu', 'Catatan', 'Mau promo', 'Kunjungan', 'Belanja', 'Outlet pertama', 'Pesanan terakhir']);
            foreach ($rows as $c) {
                fputcsv($out, [
                    $c->name, $c->phone, Customer::AGE_GROUPS[$c->age_group] ?? '', Customer::GENDERS[$c->gender] ?? '',
                    Customer::TYPES[$c->customer_type] ?? '', $c->notes, $c->marketing_consent_at ? 'Ya' : 'Tidak',
                    (int) $c->visits, Money::clean((float) $c->spent), $c->firstOutlet?->name, $c->last_order_at?->timezone($tz)->format('Y-m-d'),
                ]);
            }
            fclose($out);
        }, 'pelanggan-'.now($tz)->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function query(Request $request): Builder
    {
        $search = trim((string) $request->query('cari', ''));
        $digits = preg_replace('/\D+/', '', $search);
        $confirmed = fn ($q) => $q->where('status', GuestOrder::CONFIRMED);

        return Customer::with('firstOutlet:id,name')
            ->withCount(['orders as visits' => $confirmed])
            ->withSum(['orders as spent' => $confirmed], 'total')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")
                ->when(strlen($digits) >= 3, fn ($p) => $p->orWhere('phone', 'like', '%'.ltrim($digits, '0').'%'))))
            ->when($request->boolean('promo'), fn ($q) => $q->whereNotNull('marketing_consent_at'))
            ->orderByDesc('last_order_at')->orderByDesc('id');
    }
}
