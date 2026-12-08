<?php

namespace App\Ordering;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Models\User;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;

/**
 * Who changes an outlet's menu or tables: its manager (staff role lead) on a staff screen, or back office (gate
 * manage-menu) on the Menu and Meja & QR pages. Back office is who approves a manager's new dish, new price or removal,
 * so a change of its own is sent to Odoo at once.
 */
final class ChangedBy
{
    private function __construct(public readonly ?StaffMember $staff, public readonly ?User $user) {}

    public static function manager(StaffMember $staff): self
    {
        return new self($staff, null);
    }

    public static function backOffice(User $user): self
    {
        return new self(null, $user);
    }

    public function name(): string
    {
        return $this->staff?->name ?? $this->user->name;
    }

    public function isBackOffice(): bool
    {
        return $this->user !== null;
    }

    /** The change already recorded for this form, if it was sent before (a double tap or a resend). */
    public static function sentBefore(string $clientRef): ?Submission
    {
        return Submission::where('client_ref', $clientRef)->first();
    }

    /**
     * Records the change as a Submission, written to Odoo by PushSubmissionToOdoo. One that needs approval waits for
     * back office (/persetujuan) when a manager asks for it.
     */
    public function record(Outlet $outlet, SubmissionType $type, string $clientRef, array $payload, bool $needsApproval = false): Submission
    {
        $held = $needsApproval && ! $this->isBackOffice();
        $submission = Submission::create([
            'outlet_id' => $outlet->id,
            'staff_member_id' => $this->staff?->id,
            'user_id' => $this->user?->id,
            'type' => $type,
            'status' => $held ? SubmissionStatus::Held : SubmissionStatus::Pending,
            'client_ref' => $clientRef,
            'payload' => [...$payload, 'requested_by' => $this->name(), ...($this->isBackOffice() ? ['back_office' => true] : [])],
            'recorded_at' => now(),
        ]);
        if (! $held) {
            PushSubmissionToOdoo::dispatch($submission->id);
        }

        return $submission;
    }
}
