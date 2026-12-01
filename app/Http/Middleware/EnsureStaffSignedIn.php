<?php

namespace App\Http\Middleware;

use App\Models\StaffMember;
use App\Staff\StaffPass;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires an active staff member of the device's outlet, in one of two ways:
 * - a session from entering their current PIN on this device, not idle too long (pages and saves while signed in).
 *   Back office turning someone off, moving them to another outlet, or giving a new PIN ends their session on every
 *   device at the next tap or screen refresh (station, kitchen and bar screens stay signed in for a shift);
 * - a staff pass in the X-Staff-Pass header, for saves only (App\Staff\StaffPass). An input kept on the device
 *   without signal is recorded for the person whose pass it carries; the session is then ignored and left as is,
 *   so a late input never signs out or acts as whoever is signed in now. A new PIN voids the pass as well.
 */
class EnsureStaffSignedIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->attributes->get('device');

        if ($request->isMethod('post') && $request->hasHeader('X-Staff-Pass')) {
            $verified = StaffPass::verify($request->header('X-Staff-Pass'), $device);
            if (! $verified) {
                return $this->deny($request, 'Kartu staf tidak berlaku lagi. Masuk ulang dengan PIN, lalu catat ulang bila perlu.');
            }

            $request->attributes->set('staff', $verified['staff']);
            $request->attributes->set('staff_signed_in_at', $verified['issued_at']);

            return $next($request);
        }

        $session = $request->session();
        $idleLimit = config("staff.idle_minutes.{$device->kind}", 3) * 60;

        $staff = null;
        if ($session->get('staff.device_id') === $device->id
            && now()->timestamp - (int) $session->get('staff.last_activity', 0) <= $idleLimit) {
            $staff = StaffMember::where('outlet_id', $device->outlet_id)
                ->where('active', true)
                ->find($session->get('staff.member_id'));

            if ($staff?->pin_changed_at && $staff->pin_changed_at->timestamp > (int) $session->get('staff.signed_in_at', 0)) {
                $staff = null;
            }
        }

        if (! $staff) {
            $session->forget('staff');

            return $this->deny($request, 'Sesi staf habis. Masuk lagi dengan PIN.');
        }

        // Sessions from before staff passes existed get one now.
        if (! $session->get('staff.pass')) {
            $session->put('staff.signed_in_at', now()->timestamp);
            $session->put('staff.pass', StaffPass::issue($device, $staff));
        }

        $session->put('staff.last_activity', now()->timestamp);
        $request->attributes->set('staff', $staff);
        $request->attributes->set('staff_signed_in_at', now()->setTimestamp((int) $session->get('staff.signed_in_at', now()->timestamp)));
        Inertia::share('staffPass', $session->get('staff.pass'));

        return $next($request);
    }

    private function deny(Request $request, string $message): Response
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message], 401)
            : redirect()->route('staf.login');
    }
}
