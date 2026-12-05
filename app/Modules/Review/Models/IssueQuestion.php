<?php

declare(strict_types=1);

namespace App\Modules\Review\Models;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IssueQuestion extends Model
{
    protected $fillable = [
        'issue_id', 'position', 'body', 'options', 'asked_by_user_id',
        'answer', 'answered_by_user_id', 'answered_at', 'reported_at',
    ];

    protected $casts = ['options' => 'array', 'answered_at' => 'datetime', 'reported_at' => 'datetime'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by_user_id');
    }

    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by_user_id');
    }
}
