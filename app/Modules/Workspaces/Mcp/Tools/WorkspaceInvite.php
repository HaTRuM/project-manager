<?php

declare(strict_types=1);

namespace App\Modules\Workspaces\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Models\User;
use App\Modules\Workspaces\Models\WorkspaceInvitation;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Notifications\WorkspaceInvitationNotification;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Invite someone to the workspace by email, like the web invite form (workspace owners/admins '
    .'only). It SENDS AN EMAIL with a join link valid for 3 days; inviting the same address again '
    .'replaces the previous link. `role`: "member" (default), "admin" or "guest" (guests can read and '
    .'comment but not delete). Two steps: a call without `confirm: true` sends NOTHING and says '
    .'exactly who would get what — read it to the user, then repeat with `confirm: true`.'
)]
class WorkspaceInvite extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($r = $this->roleRefusal($workspace, 'admin')) !== null) {
            return Response::error($r);
        }

        $data = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
            'role' => 'nullable|in:admin,member,guest',
            'confirm' => 'sometimes|boolean',
        ], [
            'email.email' => '«:input» no es un email válido.',
            'role.in' => 'role debe ser "member", "admin" o "guest".',
        ])->validate();

        $email = strtolower(trim($data['email']));
        $role = $data['role'] ?? 'member';

        $existingUserId = User::query()->whereRaw('LOWER(email) = ?', [$email])->value('id');
        if ($existingUserId !== null && WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)->where('user_id', $existingUserId)->exists()) {
            return Response::error("{$email} ya es miembro de {$workspace->name}. No se ha enviado nada.");
        }

        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            $pending = WorkspaceInvitation::query()
                ->where('workspace_id', $workspace->id)->where('email', $email)
                ->whereNull('accepted_at')->whereNull('declined_at')->exists();

            return Response::error("No se ha enviado nada. Se mandaría un email a {$email} invitándole a "
                ."«{$workspace->name}» como {$role}, con un enlace válido 3 días"
                .($pending ? ' (sustituye la invitación pendiente que ya tiene)' : '')
                .". Confírmalo con el usuario y repite con email: \"{$email}\", role: \"{$role}\" y confirm: true.");
        }

        $inviter = auth()->user();
        // Same write as InvitationWriteController::store.
        $invitation = DB::transaction(fn () => WorkspaceInvitation::updateOrCreate(
            ['workspace_id' => $workspace->id, 'email' => $email],
            [
                'role' => $role,
                'token' => Str::random(64),
                'invited_by_user_id' => $inviter?->getAuthIdentifier(),
                'expires_at' => now()->addDays(3),
                'accepted_at' => null,
                'declined_at' => null,
            ],
        ));

        Notification::route('mail', $invitation->email)
            ->notify(new WorkspaceInvitationNotification($invitation, $workspace->name, $inviter?->name));

        return Response::json([
            'summary' => "Invitación enviada a {$email} para unirse a «{$workspace->name}» como {$role}. Caduca en 3 días.",
            'invitation' => [
                'email' => $invitation->email,
                'role' => $invitation->role,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()->required()->description('Email address to invite.'),
            'role' => $schema->string()->enum(['member', 'admin', 'guest'])->description('Role on joining. Defaults to "member".'),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the preview returned by a first call without it. Sends the email.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
