<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PairingController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('staf/Pair');
    }

    public function store(Request $request, CurrentTenant $tenant): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:16']]);

        // The device has no tenant yet; the pairing code is what identifies it.
        $device = Device::withoutTenancy()
            ->where('pairing_code_hash', Device::hash(Device::normalizeCode($request->input('code'))))
            ->where('pairing_expires_at', '>', now())
            ->whereNull('revoked_at')
            ->first();

        if (! $device) {
            throw ValidationException::withMessages([
                'code' => 'Kode tidak dikenali atau sudah kedaluwarsa. Minta kode baru ke back office.',
            ]);
        }

        $token = $tenant->run($device->tenant_id, fn () => $device->completePairing());

        $request->session()->forget('staff');

        return redirect()->route('staf.login')
            ->withCookie(cookie()->forever(config('staff.device_cookie'), $token, httpOnly: true, sameSite: 'lax'))
            ->with('notice', "Perangkat terpasang: {$device->name}.");
    }
}
