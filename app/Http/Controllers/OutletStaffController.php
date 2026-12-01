<?php

namespace App\Http\Controllers;

use App\Models\Outlet;
use App\Models\StaffMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office: the staff of each outlet and their PINs. A PIN is random, shown once, and stored only as a hash;
 * a new PIN, turning someone off, or moving them to another outlet ends their sessions on devices
 * (EnsureStaffSignedIn). Staff are turned off, never deleted, because their inputs point at them.
 */
class OutletStaffController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('manage-outlet-access');

        return Inertia::render('outlet-staff/Index', [
            'outlets' => Outlet::orderBy('name')->get(['id', 'name']),
            'roles' => collect(StaffMember::ROLES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'staff' => StaffMember::with('outlet:id,name')
                ->withMax('submissions as last_input_at', 'created_at')
                ->orderBy('name')
                ->get()
                ->map(fn (StaffMember $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'role' => $s->role,
                    'outlet_id' => $s->outlet_id,
                    'outlet' => $s->outlet?->name,
                    'active' => $s->active,
                    'pin_changed' => $s->pin_changed_at?->diffForHumans(),
                    'last_input' => $s->last_input_at ? Carbon::parse($s->last_input_at)->diffForHumans() : null,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-outlet-access');

        $data = $this->validated($request);
        $staff = new StaffMember(['outlet_id' => $data['outlet_id'], 'name' => $data['name'], 'role' => $data['role'], 'active' => true]);
        $pin = $staff->newPin();
        $staff->save();

        return $this->withPin($staff, $pin);
    }

    public function update(Request $request, StaffMember $staffMember): RedirectResponse
    {
        Gate::authorize('manage-outlet-access');

        $data = $this->validated($request, $staffMember);
        $staffMember->update($data);

        return back()->with('notice', $staffMember->active ? "{$staffMember->name} tersimpan." : "{$staffMember->name} dinonaktifkan dan tidak bisa masuk lagi.");
    }

    public function pin(StaffMember $staffMember): RedirectResponse
    {
        Gate::authorize('manage-outlet-access');

        $pin = $staffMember->newPin();
        $staffMember->save();

        return $this->withPin($staffMember, $pin);
    }

    private function validated(Request $request, ?StaffMember $staff = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'role' => ['required', Rule::in(array_keys(StaffMember::ROLES))],
            // Scoped to the tenant: an outlet of another tenant is "not found".
            'outlet_id' => ['required', 'integer', function ($attr, $value, $fail) {
                if (! Outlet::whereKey($value)->exists()) {
                    $fail('Outlet tidak ditemukan.');
                }
            }],
            'active' => [$staff ? 'required' : 'prohibited', 'boolean'],
        ], [], ['name' => 'nama', 'role' => 'peran', 'outlet_id' => 'outlet']);

        $data['name'] = trim(preg_replace('/\s+/', ' ', $data['name']));

        // Staff pick their own name on the outlet's shared tablet, so two people there cannot share one.
        $taken = StaffMember::where('outlet_id', $data['outlet_id'])
            ->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])
            ->when($staff, fn ($q) => $q->whereKeyNot($staff->id))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => "Sudah ada {$data['name']} di outlet ini. Tambahkan nama belakang atau inisial."]);
        }

        return $data;
    }

    private function withPin(StaffMember $staff, string $pin): RedirectResponse
    {
        return redirect()->route('outlet-staff.index')->with('pin', [
            'staff' => $staff->name,
            'outlet' => $staff->outlet->name,
            'pin' => $pin,
        ]);
    }
}
