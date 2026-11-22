<?php

namespace App\Staff;

use App\Models\Device;
use App\Models\StaffMember;
use Illuminate\Support\Carbon;

/**
 * Proof that a staff member entered their PIN on a device, issued at sign-in. Inputs kept on the device without
 * signal (resources/js/lib/outbox.ts) carry it, so when they reach the server hours later they are still recorded
 * for the person who recorded them, even after the shared tablet locked or someone else signed in.
 *
 * Signed with the app key (HMAC), bound to one device, and good for config('staff.pass_hours'). It stops working
 * when the device is revoked (ResolveStaffDevice), the staff member is turned off or moved to another outlet, or
 * their PIN changes (the pass carries a fingerprint of the PIN hash). Sent in the X-Staff-Pass header, never as a
 * cookie, so another site cannot make a browser send it.
 */
class StaffPass
{
    public static function issue(Device $device, StaffMember $staff, ?Carbon $at = null): string
    {
        $body = self::encode([
            'd' => $device->id,
            's' => $staff->id,
            't' => ($at ?? now())->timestamp,
            'p' => self::pinPrint($staff),
        ]);

        return $body.'.'.self::sign($body);
    }

    /** @return array{staff: StaffMember, issued_at: Carbon}|null */
    public static function verify(?string $pass, Device $device): ?array
    {
        if (! is_string($pass) || substr_count($pass, '.') !== 1) {
            return null;
        }

        [$body, $signature] = explode('.', $pass);
        if (! hash_equals(self::sign($body), $signature)) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        if (! is_array($data) || ($data['d'] ?? null) !== $device->id || ! is_int($data['t'] ?? null)) {
            return null;
        }

        $issued = Carbon::createFromTimestamp($data['t']);
        if ($issued->lt(now()->subHours(config('staff.pass_hours'))) || $issued->gt(now()->addMinute())) {
            return null;
        }

        // Scoped to the device's tenant (ResolveStaffDevice) and its outlet.
        $staff = StaffMember::where('outlet_id', $device->outlet_id)->where('active', true)->find($data['s'] ?? null);
        if (! $staff || ! hash_equals(self::pinPrint($staff), (string) ($data['p'] ?? ''))) {
            return null;
        }

        return ['staff' => $staff, 'issued_at' => $issued];
    }

    private static function encode(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
    }

    private static function sign(string $body): string
    {
        return hash_hmac('sha256', 'staff-pass|'.$body, config('app.key'));
    }

    /** Changes whenever the PIN changes, without revealing anything about it. */
    private static function pinPrint(StaffMember $staff): string
    {
        return substr(hash_hmac('sha256', 'staff-pin|'.$staff->pin_hash, config('app.key')), 0, 16);
    }
}
