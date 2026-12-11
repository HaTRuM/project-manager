<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One version of an offer's presentation. Reach it only through its offer. */
final class OfferDeck extends Model
{
    protected $fillable = ['offer_id', 'version', 'title', 'slides', 'css', 'created_by_user_id', 'shared_at', 'shared_by_user_id'];

    protected $casts = ['slides' => 'array', 'version' => 'integer', 'shared_at' => 'datetime'];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class)->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
