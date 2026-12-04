<?php

declare(strict_types=1);

namespace App\Modules\Agents\Support;

use App\Models\User;
use App\Modules\Agents\Models\AgentProfile;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Support\Auth\RevokeUserAccess;
use App\Support\Passport\PersonalTokens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates and manages agent identities. An agent is a user with is_agent,
 * a random password nobody knows (and login refuses agents anyway), an
 * address under the reserved .invalid TLD, and a plain `member` seat in
 * the workspace so every existing rule (assignees, scoped validation)
 * just works.
 */
final class AgentProvisioner
{
    public function __construct(private readonly PersonalTokens $personalTokens) {}

    /** @return array{agent: User, token: string} */
    public function create(Workspace $workspace, User $by, string $name, ?string $description): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($this->nameTaken($workspace, $name)) {
            throw ValidationException::withMessages(['name' => "Ya hay un agente o miembro llamado «{$name}» en este espacio."]);
        }

        $agent = DB::transaction(function () use ($workspace, $by, $name, $description): User {
            $agent = new User;
            $agent->forceFill([
                'name' => $name,
                'email' => Str::slug($name).'-'.Str::lower(Str::random(6)).'@agents.invalid',
                'password' => Str::random(64),
                'email_verified_at' => now(),
                'is_agent' => true,
            ])->save();

            WorkspaceMember::query()->create([
                'workspace_id' => $workspace->id, 'user_id' => $agent->id, 'role' => 'member', 'joined_at' => now(),
            ]);
            AgentProfile::query()->create([
                'user_id' => $agent->id, 'workspace_id' => $workspace->id,
                'description' => $description, 'created_by_user_id' => $by->id,
            ]);

            return $agent;
        });

        return ['agent' => $agent, 'token' => $this->issueToken($agent)];
    }

    /** A fresh MCP token for the agent; previous ones keep working until revoked. */
    public function issueToken(User $agent): string
    {
        $this->personalTokens->ensureClient();

        return $agent->createToken('Agente: '.$agent->name, ['mcp'])->accessToken;
    }

    /** Revokes every token and session the agent has, keeping it and its history. */
    public function revokeTokens(User $agent): void
    {
        RevokeUserAccess::for($agent);
    }

    /** Agents keep their history (who did what); disabling cuts access for good. */
    public function disable(User $agent): void
    {
        RevokeUserAccess::for($agent);
        $agent->forceFill(['disabled_at' => now()])->save();
    }

    /** @return string The new secret, shown once. */
    public function setWebhook(User $agent, ?string $url): ?string
    {
        $profile = $agent->agentProfile()->firstOrFail();
        if ($url === null || trim($url) === '') {
            $profile->update(['webhook_url' => null, 'webhook_secret' => null]);

            return null;
        }

        if (($problem = WebhookTarget::problem($url)) !== null) {
            throw ValidationException::withMessages(['webhook_url' => $problem]);
        }

        $secret = 'whsec_'.Str::random(40);
        $profile->update(['webhook_url' => trim($url), 'webhook_secret' => $secret]);

        return $secret;
    }

    private function nameTaken(Workspace $workspace, string $name): bool
    {
        $norm = Str::lower(Str::ascii($name));

        return User::query()
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->select('user_id'))
            ->pluck('name')
            ->contains(fn (string $n): bool => Str::lower(Str::ascii($n)) === $norm);
    }
}
