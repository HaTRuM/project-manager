<?php

declare(strict_types=1);

namespace App\Modules\Changes\Models;

use App\Modules\Integrations\Github\Models\GithubPullRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PullRequestFile extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'pull_request_id', 'path', 'path_hash', 'previous_path', 'module', 'status',
        'additions', 'deletions', 'is_test', 'is_noise',
    ];

    protected $casts = ['is_test' => 'boolean', 'is_noise' => 'boolean'];

    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(GithubPullRequest::class, 'pull_request_id');
    }
}
