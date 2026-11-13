<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Outlet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Back office: register outlet phones and tablets, issue pairing codes, revoke lost devices. */
class DeviceController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('devices/Index', [
            'outlets' => Outlet::orderBy('name')->get(['id', 'name']),
            'devices' => Device::with('outlet:id,name')->latest()->get()->map(fn (Device $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'kind' => $d->kind,
                'outlet' => $d->outlet->name,
                'state' => match (true) {
                    $d->revoked_at !== null => 'revoked',
                    $d->token_hash !== null => 'paired',
                    $d->pairing_expires_at?->isFuture() => 'waiting',
                    default => 'expired',
                },
                'last_seen_at' => $d->last_seen_at?->diffForHumans(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', Rule::in(Device::KINDS)],
            'outlet_id' => ['required', 'integer', function ($attr, $value, $fail) {
                if (! Outlet::whereKey($value)->exists()) {
                    $fail('Outlet tidak ditemukan.');
                }
            }],
        ]);

        $device = Device::create($data);

        return $this->withCode($device);
    }

    /** New code for a device that was never paired, lost its cookie, or is being moved to new hardware. */
    public function pairingCode(Device $device): RedirectResponse
    {
        return $this->withCode($device);
    }

    public function destroy(Device $device): RedirectResponse
    {
        $device->forceFill([
            'revoked_at' => now(),
            'token_hash' => null,
            'pairing_code_hash' => null,
            'pairing_expires_at' => null,
        ])->save();

        return back()->with('notice', "Akses {$device->name} dicabut.");
    }

    private function withCode(Device $device): RedirectResponse
    {
        return redirect()->route('devices.index')->with('pairing', [
            'device' => $device->name,
            'code' => $device->issuePairingCode(),
            'minutes' => config('staff.pairing_minutes'),
        ]);
    }
}
