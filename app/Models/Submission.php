<?php

namespace App\Models;

use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Submission extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = [
        'tenant_id', 'outlet_id', 'staff_member_id', 'user_id',
        'type', 'payload', 'status', 'client_ref', 'recorded_at',
    ];

    protected static function booted(): void
    {
        // Inputs saved straight away were recorded when they arrived; queued ones bring their own time.
        static::creating(fn (Submission $s) => $s->recorded_at ??= now());
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'type' => SubmissionType::class,
            'status' => SubmissionStatus::class,
            'recorded_at' => 'datetime',
            'sent_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class);
    }

    /** The back office user who recorded it, when it did not come from a staff device. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
