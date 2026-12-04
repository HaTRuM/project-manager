<?php

declare(strict_types=1);

namespace App\Modules\Review\Models;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * A piece of work handed in for review. `evidence` is a list of
 * {criterion_id, met, note}; mockups and videos are media in the
 * "evidence" collection, kept even when the delivery loses.
 */
class Delivery extends Model implements HasMedia
{
    use InteractsWithMedia;

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const SUPERSEDED = 'superseded';

    protected $fillable = [
        'issue_id', 'submitted_by_user_id', 'summary', 'preview_url', 'evidence', 'status',
        'decided_by_user_id', 'decided_at', 'feedback', 'shared_with_client',
        'client_verdict', 'client_note', 'client_verdict_at',
    ];

    protected $casts = [
        'evidence' => 'array',
        'decided_at' => 'datetime',
        'client_verdict_at' => 'datetime',
        'shared_with_client' => 'boolean',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('evidence');
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
