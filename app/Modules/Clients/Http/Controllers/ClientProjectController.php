<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;

final class ClientProjectController
{
    public function attach(int $client, int $project): RedirectResponse
    {
        [$c, $p] = $this->resolve($client, $project);
        $p->forceFill(['client_id' => $c->id])->save();

        Toast::success('Proyecto asignado al cliente.');

        return back();
    }

    public function detach(int $client, int $project): RedirectResponse
    {
        [$c, $p] = $this->resolve($client, $project);
        abort_unless((int) $p->client_id === $c->id, 404);
        $p->forceFill(['client_id' => null])->save();

        Toast::success('Proyecto desvinculado del cliente.');

        return back();
    }

    /** @return array{Client, Project} */
    private function resolve(int $client, int $project): array
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);

        $c = Client::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($client);
        $p = Project::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($project);

        return [$c, $p];
    }
}
