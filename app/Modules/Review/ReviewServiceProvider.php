<?php

declare(strict_types=1);

namespace App\Modules\Review;

use App\Core\Registries\ModuleRegistry;
use App\Core\Support\ModuleServiceProvider;
use App\Modules\Review\Support\EvidenceMedia;

final class ReviewServiceProvider extends ModuleServiceProvider
{
    public function slug(): string
    {
        return 'review';
    }

    public function boot(): void
    {
        parent::boot();

        $this->app->make(ModuleRegistry::class)->register(new ReviewModuleManifest);

        // Videos are evidence too: the library default (10 MB) is too small.
        config(['media-library.max_file_size' => max(
            (int) config('media-library.max_file_size'),
            EvidenceMedia::MAX_MB * 1024 * 1024,
        )]);
    }
}
