<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class OfferPackage extends Model
{
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    protected $fillable = [
        'offer_id', 'title', 'description', 'price_cents', 'lead_time_days', 'position',
        'dev_priority', 'status', 'decided_at', 'decided_by_user_id', 'snapshot',
    ];

    protected $casts = [
        'price_cents' => 'integer',
        'lead_time_days' => 'integer',
        'position' => 'integer',
        'dev_priority' => 'integer',
        'decided_at' => 'datetime',
        'snapshot' => 'array',
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function issues(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'offer_package_issue')->withoutGlobalScopes();
    }

    /** Packages this one needs before it can be developed. */
    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'offer_package_dependencies', 'offer_package_id', 'depends_on_package_id');
    }

    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'offer_package_dependencies', 'depends_on_package_id', 'offer_package_id');
    }

    public function vatCents(int $rate): int
    {
        return intdiv($this->price_cents * $rate + 50, 100);
    }
}
