<?php

declare(strict_types=1);

namespace App\Modules\Clients;

use App\Core\Registries\ModuleRegistry;
use App\Core\Support\ModuleServiceProvider;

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
    }
}
