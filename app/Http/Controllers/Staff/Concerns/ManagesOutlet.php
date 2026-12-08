<?php

namespace App\Http\Controllers\Staff\Concerns;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Http\Request;

/**
 * Staff screens only the outlet's manager (staff role lead) may open: keeping the tables and the menu. A change that
 * reaches Odoo is a Submission like any input from a device, carrying the form's client_ref so a double tap or a
 * resend records it once.
 */
trait ManagesOutlet
{
    protected function manager(Request $request): StaffMember
    {
        $staff = $request->attributes->get('staff');
        abort_unless($staff instanceof StaffMember && $staff->isManager(), 403, 'Hanya kepala outlet yang bisa membuka halaman ini.');

        return $staff;
    }

    /** The change already recorded for this form, if it was sent before. */
    protected function sentBefore(string $clientRef): ?Submission
    {
        return Submission::where('client_ref', $clientRef)->first();
    }

    protected function queue(Request $request, StaffMember $staff, SubmissionType $type, string $clientRef, array $payload, bool $held = false): Submission
    {
        $submission = Submission::create([
            'outlet_id' => $request->attributes->get('device')->outlet_id,
            'staff_member_id' => $staff->id,
            'type' => $type,
            'status' => $held ? SubmissionStatus::Held : SubmissionStatus::Pending,
            'client_ref' => $clientRef,
            'payload' => [...$payload, 'requested_by' => $staff->name],
            'recorded_at' => now(),
        ]);
        if (! $held) {
            PushSubmissionToOdoo::dispatch($submission->id);
        }

        return $submission;
    }
}
