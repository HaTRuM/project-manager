<?php

declare(strict_types=1);

namespace App\Modules\Review\Models;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Decision extends Model
{
    protected $fillable = ['issue_id', 'chosen_issue_id', 'chosen_delivery_id', 'rationale', 'decided_by_user_id'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function chosenIssue(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'chosen_issue_id');
    }

    public function chosenDelivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'chosen_delivery_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
