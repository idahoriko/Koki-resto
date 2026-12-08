<?php

namespace App\Http\Controllers\Staff\Concerns;

use App\Models\Outlet;
use App\Models\StaffMember;
use App\Ordering\ChangedBy;
use Illuminate\Http\Request;

/**
 * Staff screens only the outlet's manager (staff role lead) may open: keeping the tables and the menu of the device's
 * outlet. The rules are shared with back office (App\Ordering\MenuEditor and TableEditor).
 */
trait ManagesOutlet
{
    protected function manager(Request $request): StaffMember
    {
        $staff = $request->attributes->get('staff');
        abort_unless($staff instanceof StaffMember && $staff->isManager(), 403, 'Hanya kepala outlet yang bisa membuka halaman ini.');

        return $staff;
    }

    /** The manager, as who asks for a change. */
    protected function changedBy(Request $request): ChangedBy
    {
        return ChangedBy::manager($this->manager($request));
    }

    /** The outlet of the device: never one sent by the browser. */
    protected function outlet(Request $request): Outlet
    {
        return $request->attributes->get('device')->outlet;
    }
}
