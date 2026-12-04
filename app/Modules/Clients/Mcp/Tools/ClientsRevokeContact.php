<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Models\User;
use App\Modules\Clients\Support\PortalAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Revoke a client contact\'s portal access: their account is disabled and signed out everywhere (their '
    .'comments stay). Workspace owners and admins only. Two steps: a call without `confirm: true` changes '
    .'NOTHING and says whose access would go — read it back to the user and ask; then call again with '
    .'`confirm: true`. `client` is its id or words of its name or email; `contact` is the contact\'s email '
    .'or words of their name (only active contacts of that client match).'
)]
class ClientsRevokeContact extends Tool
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
            'contact' => 'required|string|max:255',
            'confirm' => 'sometimes|boolean',
        ], [], ['client' => 'cliente', 'contact' => 'contacto']);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$client, $error] = $this->resolveClient($workspace, (string) $data['client']);
        if ($client === null) {
            return Response::error((string) $error);
        }

        $contacts = User::query()->where('client_id', $client->id)->whereNull('disabled_at')->orderBy('id')->get();
        if ($contacts->isEmpty()) {
            return Response::error("«{$client->displayName()}» no tiene ningún contacto con acceso al portal.");
        }

        $reference = trim((string) $data['contact']);
        $matches = $contacts->filter(fn (User $u): bool => strcasecmp((string) $u->email, $reference) === 0);
        if ($matches->isEmpty()) {
            $matches = $contacts->filter(fn (User $u): bool => $this->matchesWords($u->name.' '.$u->email, $reference));
        }
        $listing = $contacts->map(fn (User $u): string => "{$u->name} <{$u->email}>")->implode(', ');
        if ($matches->isEmpty()) {
            return Response::error("Ningún contacto de «{$client->displayName()}» coincide con «{$reference}». Contactos: {$listing}.");
        }
        if ($matches->count() > 1) {
            return Response::error("Varios contactos coinciden con «{$reference}»: "
                .$matches->map(fn (User $u): string => "{$u->name} <{$u->email}>")->implode(', ').'. Repite con su email.');
        }

        $contact = $matches->first();
        $what = "el acceso al portal de {$contact->name} <{$contact->email}> (contacto de «{$client->displayName()}»)";

        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            return Response::error("No se ha cambiado nada. Se revocaría {$what}: se le cerraría la sesión y no podría volver a entrar. Confírmalo con el usuario y repite con confirm: true.");
        }

        DB::transaction(fn () => PortalAccess::revoke($contact));

        return Response::json([
            'summary' => "Revocado {$what}.",
            'client' => $client->displayName(),
            'contact' => ['name' => $contact->name, 'email' => $contact->email],
            'revoked' => true,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->string()->description('Client id, or words of its name or email.')->required(),
            'contact' => $schema->string()->description('The contact\'s email, or words of their name.')->required(),
            'confirm' => $schema->boolean()->description('true only after the user confirmed what a first call without it read back.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
