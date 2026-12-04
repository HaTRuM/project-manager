<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\PortalAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Invite a person into a client\'s portal (read-only view of the client\'s projects, tasks and offers, '
    .'where they comment and accept or reject offer packages). Sends an EMAIL with a link valid for 7 days. '
    .'Workspace owners and admins only. Outward, so two steps: a call without `confirm: true` sends NOTHING '
    .'and says who would be invited to which client — read it back to the user and ask; then call again '
    .'with `confirm: true`. An email that already has an account (staff or another client) is refused. '
    .'`client` is its id or words of its name or email.'
)]
class ClientsInvite extends Tool
{
    use ResolvesWorkspace;
    use SpeaksClientsDomain;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'admin')) !== null) {
            return Response::error($refusal);
        }

        $validator = Validator::make($request->all(), [
            'client' => 'required|string|max:200',
            'email' => 'required|email|max:255',
            'confirm' => 'sometimes|boolean',
        ], [], ['client' => 'cliente']);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$client, $error] = $this->resolveClient($workspace, (string) $data['client']);
        if ($client === null) {
            return Response::error((string) $error);
        }

        $email = mb_strtolower(trim((string) $data['email']));
        try {
            PortalAccess::ensureInvitable($email);
        } catch (ValidationException $e) {
            return Response::error((string) collect($e->errors())->flatten()->first());
        }

        $what = "una invitación al portal de «{$client->displayName()}» a {$email} (el enlace caduca en "
            .PortalAccess::INVITATION_TTL_DAYS.' días; verá sus proyectos, tareas y presupuestos)';

        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            return Response::error("No se ha enviado nada. Se enviaría por email {$what}. Confírmalo con el usuario y repite con confirm: true.");
        }

        PortalAccess::invite($workspace, $client, $email, auth()->user());

        return Response::json([
            'summary' => "Enviada {$what}.",
            'client' => $client->displayName(),
            'email' => $email,
            'expires_in_days' => PortalAccess::INVITATION_TTL_DAYS,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->string()->description('Client id, or words of its name or email.')->required(),
            'email' => $schema->string()->description('Address of the person to invite.')->required(),
            'confirm' => $schema->boolean()->description('true only after the user confirmed what a first call without it read back.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
