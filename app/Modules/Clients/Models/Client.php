<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use App\Core\Concerns\BelongsToWorkspace;
use App\Models\User;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client: a person (first + last name) or a company (razón social).
 * Owns projects and has contact users who sign in to the portal.
 */
final class Client extends Model
{
    use BelongsToWorkspace;

    public const TYPE_PERSON = 'persona';

    public const TYPE_COMPANY = 'empresa';

    protected $fillable = [
        'workspace_id',
        'type',
        'first_name',
        'last_name',
        'company_name',
        'tax_id',
        'email',
        'phone',
        'notes',
        'archived_at',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
    ];

    public function displayName(): string
    {
        if ($this->type === self::TYPE_COMPANY) {
            return (string) $this->company_name;
        }

        return trim($this->first_name.' '.$this->last_name);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(ClientInvitation::class);
    }
}
