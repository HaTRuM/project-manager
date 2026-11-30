<?php

declare(strict_types=1);

namespace App\Modules\Teams\Models;

use App\Core\Concerns\BelongsToWorkspace;
use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Team extends Model
{
    use BelongsToWorkspace, HasFactory;

    protected $fillable = [
        'workspace_id',
        'name',
        'key',
        'description',
        'icon',
        'color',
        'issue_counter',
        'private',
        'github_repo_full_name',
        'sprint_length_weeks',
        'sprint_start_weekday',
    ];

    protected $casts = [
        'private' => 'boolean',
        'issue_counter' => 'integer',
        'sprint_length_weeks' => 'integer',
        'sprint_start_weekday' => 'integer',
    ];

    public function members(): HasMany
    {
        return $this->hasMany(TeamMember::class);
    }

    public function workflowStates(): HasMany
    {
        return $this->hasMany(WorkflowState::class)->orderBy('position');
    }

    public function labels(): HasMany
    {
        return $this->hasMany(Label::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /**
     * Reserve the next issue number for this team.
     *
     * The counter is bumped with a single `issue_counter = issue_counter + 1`
     * in SQL and read back under a row lock inside the same transaction, so
     * concurrent creates can never hand out the same number (the UPDATE holds
     * the row lock until the caller's transaction commits). Call it from
     * inside the transaction that inserts the issue.
     */
    public function claimNextIssueNumber(): int
    {
        return DB::transaction(function (): int {
            static::query()->withoutGlobalScopes()->whereKey($this->getKey())->increment('issue_counter');

            $next = (int) static::query()->withoutGlobalScopes()
                ->whereKey($this->getKey())
                ->lockForUpdate()
                ->value('issue_counter');

            $this->setAttribute('issue_counter', $next);
            $this->syncOriginalAttribute('issue_counter');

            return $next;
        });
    }
}
