<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\StaffMember;
use App\Staff\StaffPass;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SessionController extends Controller
{
    public function create(Request $request): Response
    {
        $device = $request->attributes->get('device');

        return Inertia::render('staf/Login', [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => StaffMember::where('outlet_id', $device->outlet_id)
                ->where('active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'role']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $device = $request->attributes->get('device');
        $data = $request->validate([
            'staff_member_id' => ['required', 'integer'],
            'pin' => ['required', 'digits_between:4,6'],
        ]);

        // Only staff of this device's outlet can sign in here (scoped to the device's tenant too).
        $staff = StaffMember::where('outlet_id', $device->outlet_id)->where('active', true)->find($data['staff_member_id']);

        if (! $staff) {
            throw ValidationException::withMessages(['staff_member_id' => 'Nama tidak terdaftar di outlet ini.']);
        }

        $key = "staff-pin:{$device->id}:{$staff->id}";

        if (RateLimiter::tooManyAttempts($key, config('staff.pin_attempts'))) {
            $seconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages(['pin' => "Terlalu banyak PIN salah. Coba lagi dalam {$seconds} detik."]);
        }

        if (! $staff->pin_hash || ! Hash::check($data['pin'], $staff->pin_hash)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['pin' => 'PIN salah.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put('staff', [
            'device_id' => $device->id,
            'member_id' => $staff->id,
            'signed_in_at' => now()->timestamp,
            'last_activity' => now()->timestamp,
            // Carried by inputs kept on the device without signal (App\Staff\StaffPass).
            'pass' => StaffPass::issue($device, $staff),
        ]);

        $to = match (true) {
            $device->isStation() => route('staf.orders.index'),
            $device->isCashier() => route('staf.cashier.index'),
            $device->isPass() => route('staf.ready.index'),
            $device->isPrinter() => route('staf.printer.index'),
            $device->displayStation() !== null => route('staf.display.index', $device->displayStation()),
            default => route('staf.home'),
        };

        return redirect($to)->with('notice', "Masuk sebagai {$staff->name}.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget('staff');

        return redirect()->route('staf.login');
    }
}
