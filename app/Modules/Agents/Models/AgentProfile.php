<?php

declare(strict_types=1);

namespace App\Modules\Agents\Models;

use App\Models\User;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AgentProfile extends Model
{
    protected $fillable = ['user_id', 'workspace_id', 'description', 'webhook_url', 'webhook_secret', 'created_by_user_id'];

    protected $casts = ['webhook_secret' => 'encrypted'];

    protected $hidden = ['webhook_secret'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
