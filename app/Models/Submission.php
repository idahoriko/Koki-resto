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
        'type', 'payload', 'status', 'client_ref',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'type' => SubmissionType::class,
            'status' => SubmissionStatus::class,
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
}
