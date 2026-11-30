<?php

declare(strict_types=1);

namespace App\Modules\Clients;

use App\Core\Registries\ModuleRegistry;
use App\Core\Support\ModuleServiceProvider;
use App\Modules\Clients\Observers\SupportReplyObserver;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;

final class ClientsServiceProvider extends ModuleServiceProvider
{
    public function slug(): string
    {
        return 'clients';
    }

    public function boot(): void
    {
        parent::boot();

        $this->app->make(ModuleRegistry::class)->register(new ClientsModuleManifest);

        $replies = $this->app->make(SupportReplyObserver::class);
        Comment::created(fn (Comment $c) => $replies->commentCreated($c));
        Issue::updated(fn (Issue $i) => $replies->issueUpdated($i));
    }
}
