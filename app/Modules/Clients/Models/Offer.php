<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use App\Core\Concerns\BelongsToWorkspace;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Offer extends Model
{
    use BelongsToWorkspace;

    public const DRAFT = 'draft';

    public const SENT = 'sent';

    protected $fillable = [
        'workspace_id', 'client_id', 'project_id', 'number', 'title', 'intro',
        'status', 'vat_rate', 'valid_until', 'sent_at', 'created_by_user_id',
    ];

    protected $casts = [
        'vat_rate' => 'integer',
        'valid_until' => 'date',
        'sent_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function packages(): HasMany
    {
        return $this->hasMany(OfferPackage::class)->orderBy('position')->orderBy('id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    /** Sent and still open for decisions. */
    public function isOpen(): bool
    {
        return $this->status === self::SENT
            && ($this->valid_until === null || ! $this->valid_until->endOfDay()->isPast());
    }
}
