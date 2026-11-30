<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Team;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SupportWidget extends Model
{
    protected $fillable = [
        'workspace_id', 'project_id', 'team_id', 'public_key', 'secret',
        'secret_revealed', 'allowed_origins', 'enabled',
    ];

    protected $casts = [
        'secret' => 'encrypted',
        'secret_revealed' => 'boolean',
        'allowed_origins' => 'array',
        'enabled' => 'boolean',
    ];

    protected $hidden = ['secret'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withoutGlobalScopes();
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withoutGlobalScopes();
    }

    public function allows(?string $origin): bool
    {
        return $origin !== null && in_array(rtrim($origin, '/'), $this->allowed_origins ?? [], true);
    }
}
