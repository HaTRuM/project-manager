<?php

declare(strict_types=1);

namespace App\Modules\Review\Models;

use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IssueCriterion extends Model
{
    protected $table = 'issue_criteria';

    protected $fillable = ['issue_id', 'position', 'text'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
