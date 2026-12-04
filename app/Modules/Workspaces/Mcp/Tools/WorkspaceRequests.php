<?php

declare(strict_types=1);

namespace App\Modules\Workspaces\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceJoinRequest;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Notifications\WorkspaceJoinDecisionNotification;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Pending requests to join the workspace (workspace owners/admins only, like the web). '
    .'`action`: "list" shows who asked; "approve" makes the person a member; "reject" turns them '
    .'down. Pick the request by the requester\'s `email`. Approving or rejecting EMAILS the requester, '
    .'so it takes two steps: a call without `confirm: true` changes and sends NOTHING and says what '
    .'would happen — read it to the user, then repeat with `confirm: true`.'
)]
class WorkspaceRequests extends Tool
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
            'action' => 'required|in:list,approve,reject',
            'email' => 'required_unless:action,list|nullable|string|max:255',
            'confirm' => 'sometimes|boolean',
        ])->validate();

        $pending = WorkspaceJoinRequest::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'pending')
            ->with('user:id,name,email')
            ->orderBy('id')
            ->get();

        if ($data['action'] === 'list') {
            return Response::json([
                'summary' => $pending->count().' solicitud(es) pendiente(s) para unirse a «'.$workspace->name.'».',
                'requests' => $pending->map(fn (WorkspaceJoinRequest $r): array => [
                    'name' => $r->user?->name,
                    'email' => $r->user?->email,
                    'message' => $r->message,
                    'requested_at' => $r->created_at?->toIso8601String(),
                ])->values()->all(),
            ]);
        }

        $email = mb_strtolower(trim((string) $data['email']));
        $jr = $pending->first(fn (WorkspaceJoinRequest $r): bool => mb_strtolower((string) $r->user?->email) === $email);
        if ($jr === null) {
            return Response::error("No hay ninguna solicitud pendiente de «{$email}». Pendientes: "
                .($pending->map(fn (WorkspaceJoinRequest $r): string => (string) $r->user?->email)->implode(', ') ?: '(ninguna)')
                .'. No se ha cambiado nada.');
        }

        $approve = $data['action'] === 'approve';
        $who = "{$jr->user?->name} <{$jr->user?->email}>";

        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            return Response::error('No se ha cambiado ni enviado nada. '
                .($approve ? "Se aceptaría a {$who} como miembro de «{$workspace->name}»" : "Se rechazaría la solicitud de {$who}")
                .' y se le avisaría por email. Confírmalo con el usuario y repite con '
                ."action: \"{$data['action']}\", email: \"{$email}\" y confirm: true.");
        }

        $this->decide($workspace, $jr, $approve);

        return Response::json([
            'summary' => $approve
                ? "{$who} ya es miembro de «{$workspace->name}». Se le ha avisado por email."
                : "Solicitud de {$who} rechazada. Se le ha avisado por email.",
            'email' => $jr->user?->email,
            'status' => $approve ? 'approved' : 'rejected',
        ]);
    }

    /** Same effect as JoinRequestController::decide. */
    private function decide(Workspace $workspace, WorkspaceJoinRequest $jr, bool $approve): void
    {
        DB::transaction(function () use ($jr, $approve): void {
            if ($approve) {
                WorkspaceMember::query()->firstOrCreate(
                    ['workspace_id' => $jr->workspace_id, 'user_id' => $jr->user_id],
                    ['role' => 'member', 'joined_at' => now()],
                );
            }
            $jr->update([
                'status' => $approve ? 'approved' : 'rejected',
                'responded_by_user_id' => auth()->id(),
                'responded_at' => now(),
            ]);
        });

        $jr->user?->notify(new WorkspaceJoinDecisionNotification($workspace, $approve));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'approve', 'reject'])->required()->description('"list", "approve" or "reject".'),
            'email' => $schema->string()->description('approve/reject: the requester\'s email (from "list").'),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the preview returned by a first call without it. Sends the email.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
