<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use Illuminate\Database\Eloquent\Model;

/** An image for the offer's presentation, embedded in it when shown. */
final class OfferImage extends Model
{
    protected $fillable = ['offer_id', 'path', 'mime', 'name', 'size', 'created_by_user_id'];
}
