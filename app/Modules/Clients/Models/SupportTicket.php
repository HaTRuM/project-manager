<?php

declare(strict_types=1);

namespace App\Modules\Clients\Models;

use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Support metadata of an issue that came in through the widget. */
final class SupportTicket extends Model
{
    public const KINDS = ['incidencia', 'duda', 'mejora'];

    protected $fillable = [
        'issue_id', 'support_widget_id', 'kind', 'reporter_name', 'reporter_email',
        'reporter_external_id', 'verified', 'page_url', 'user_agent', 'app_version', 'viewport',
    ];

    protected $casts = ['verified' => 'boolean'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class)->withoutGlobalScopes();
    }

    public function widget(): BelongsTo
    {
        return $this->belongsTo(SupportWidget::class, 'support_widget_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(SupportTicketFile::class);
    }
}
