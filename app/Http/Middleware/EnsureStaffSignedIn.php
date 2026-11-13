<?php

namespace App\Http\Middleware;

use App\Models\StaffMember;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Requires a staff member who entered their PIN on this device and has not been idle too long. */
class EnsureStaffSignedIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->attributes->get('device');
        $session = $request->session();
        $idleLimit = config("staff.idle_minutes.{$device->kind}", 3) * 60;

        $staff = null;
        if ($session->get('staff.device_id') === $device->id
            && now()->timestamp - (int) $session->get('staff.last_activity', 0) <= $idleLimit) {
            $staff = StaffMember::where('outlet_id', $device->outlet_id)
                ->where('active', true)
                ->find($session->get('staff.member_id'));
        }

        if (! $staff) {
            $session->forget('staff');

            return redirect()->route('staf.login');
        }

        $session->put('staff.last_activity', now()->timestamp);
        $request->attributes->set('staff', $staff);

        return $next($request);
    }
}
