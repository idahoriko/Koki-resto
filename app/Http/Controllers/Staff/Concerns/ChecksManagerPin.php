<?php

namespace App\Http\Controllers\Staff\Concerns;

use App\Models\Device;
use App\Models\StaffMember;
use App\Ordering\CancelGuestOrder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** An action on a staff screen approved by the outlet's manager (staff role lead) with their PIN, wrong PINs limited. */
trait ChecksManagerPin
{
    protected function managerByPin(Device $device, int $managerId, string $pin): StaffMember
    {
        $manager = StaffMember::where('outlet_id', $device->outlet_id)->where('role', CancelGuestOrder::MANAGER_ROLE)
            ->where('active', true)->find($managerId);
        if (! $manager) {
            throw ValidationException::withMessages(['manager_id' => 'Pilih manager outlet ini.']);
        }
        $key = "void-pin:{$device->id}:{$manager->id}";
        if (RateLimiter::tooManyAttempts($key, config('staff.pin_attempts'))) {
            throw ValidationException::withMessages(['pin' => 'Terlalu banyak PIN salah. Coba lagi dalam '.RateLimiter::availableIn($key).' detik.']);
        }
        if (! $manager->pin_hash || ! Hash::check($pin, $manager->pin_hash)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['pin' => 'PIN manager salah.']);
        }
        RateLimiter::clear($key);

        return $manager;
    }
}
