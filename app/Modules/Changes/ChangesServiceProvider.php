<?php

declare(strict_types=1);

namespace App\Modules\Changes;

use App\Core\Registries\ModuleRegistry;
use App\Core\Support\ModuleServiceProvider;
use App\Modules\Changes\Console\BackfillChangesCommand;

final class ChangesServiceProvider extends ModuleServiceProvider
{
    public function slug(): string
    {
        return 'changes';
    }

    public function boot(): void
    {
        parent::boot();

        $this->app->make(ModuleRegistry::class)->register(new ChangesModuleManifest);

        if ($this->app->runningInConsole()) {
            $this->commands([BackfillChangesCommand::class]);
        }
    }
}
