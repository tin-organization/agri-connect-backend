<?php

namespace App\Models;

use App\Enums\AdminActionType;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit row for a direct admin action (BE-9.1, backend plan §3.15, decision AD6).
 * `target_label` keeps the name/title at action time so the log survives a deletion.
 * Report decisions stay audited on `reports` (`decided_by`, `decided_at`, `decision_note`).
 */
class AdminAction extends Model
{
    public const UPDATED_AT = null;

    public const TARGET_USER = 'user';
    public const TARGET_PRODUCE = 'produce';
    public const TARGET_EQUIPMENT = 'equipment';
    public const TARGET_BLOG = 'blog';

    protected $fillable = [
        'admin_id',
        'action',
        'target_type',
        'target_id',
        'target_label',
        'reason',
        'meta',
    ];

    protected $casts = [
        'admin_id' => 'integer',
        'action' => AdminActionType::class,
        'target_id' => 'integer',
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
