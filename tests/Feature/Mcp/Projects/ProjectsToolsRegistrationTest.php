<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use Laravel\Mcp\Server\Transport\FakeTransporter;

it('registers the projects and initiatives write tools on the server', function () {
    $server = new AimsServer(new FakeTransporter);
    $server->start();

    $names = $server->createContext()->tools()->map(fn ($tool): string => $tool->name())->all();

    expect($names)->toContain(
        'projects-trash', 'projects-restore', 'projects-delete', 'milestones-update',
        'projects-members', 'projects-labels', 'projects-resources', 'backlog-reorder',
        'initiatives-update', 'initiatives-projects',
    );
});
