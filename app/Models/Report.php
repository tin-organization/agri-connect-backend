<?php

namespace App\Models;

use App\Enums\ReportDecision;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * A user's report of a message, listing (produce/equipment) or blog post (BE-5.4, backend plan
 * §3.10, decisions MOD1–MOD4). The content snapshot is taken at report time and stays even if
 * the target is later edited or deleted. The AI report is advisory; an admin always decides.
 */
class Report extends Model
{
    protected $fillable = [
        'reporter_id',
        'reportable_type',
        'reportable_id',
        'reported_user_id',
        'reason',
        'details',
        'snapshot',
        'snapshot_hash',
        'status',
        'ai_report',
        'ai_model',
        'ai_checked_at',
        'decision',
        'decision_note',
        'decided_by',
        'decided_at',
    ];

    protected $casts = [
        'reporter_id' => 'integer',
        'reportable_id' => 'integer',
        'reported_user_id' => 'integer',
        'decided_by' => 'integer',
        'reason' => ReportReason::class,
        'status' => ReportStatus::class,
        'decision' => ReportDecision::class,
        'snapshot' => 'array',
        'ai_report' => 'array',
        'ai_checked_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reportedUser()
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The reported model; null once it has been deleted (the snapshot stays). */
    public function reportable()
    {
        return $this->morphTo();
    }
}
