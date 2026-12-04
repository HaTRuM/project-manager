<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Github\Http\Controllers;

use App\Modules\Integrations\Github\GithubAppService;
use App\Modules\Integrations\Github\GithubEventIngester;
use App\Modules\Integrations\Github\GithubWebhookHandler;
use App\Modules\Integrations\Github\LinkPullRequestAction;
use App\Modules\Integrations\Github\Models\GithubInstallation;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Support\WorkspaceRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Handles the install round-trip with GitHub plus the webhook endpoint.
 *
 *   GET  /gh/install                     — redirect to github.com/apps/.../installations/new
 *   GET  /gh/install/callback            — record installation, kick off sync
 *   POST /gh/webhook                     — receive events
 */
final class GithubAppController
{
    private const STATE_SESSION_KEY = 'github_app_install_state';

    public function __construct(
        private readonly GithubAppService $github,
        private readonly GithubWebhookHandler $webhook,
        private readonly LinkPullRequestAction $linkPr,
        private readonly GithubEventIngester $ingester,
    ) {}

    public function install(Request $request): RedirectResponse
    {
        $workspace = $this->currentWorkspace();
        if ($workspace === null || ! $this->isWorkspaceAdmin($workspace)) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'Solo los administradores pueden instalar la GitHub App.',
            ]);
        }

        // One-time nonce bound to this session and workspace. The callback
        // only trusts the workspace stored here, never one from the URL.
        $nonce = Str::random(40);
        $request->session()->put(self::STATE_SESSION_KEY, [
            'nonce' => $nonce,
            'workspace_id' => $workspace->id,
        ]);

        return redirect()->away($this->github->installUrl($nonce));
    }

    public function installCallback(Request $request): RedirectResponse
    {
        $installationId = (string) $request->query('installation_id', '');
        $setupAction = (string) $request->query('setup_action', '');
        $state = (string) $request->query('state', '');

        if ($installationId === '') {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'GitHub no ha devuelto un installation_id.',
            ]);
        }

        $pending = $request->session()->pull(self::STATE_SESSION_KEY);
        $workspace = null;
        if (is_array($pending)
            && is_string($pending['nonce'] ?? null)
            && $state !== ''
            && hash_equals($pending['nonce'], $state)) {
            $workspace = Workspace::query()->find($pending['workspace_id'] ?? null);
        }
        $owner = GithubInstallation::query()
            ->where('installation_id', $installationId)
            ->value('workspace_id');

        // Updates made on github.com come back without our state. Accept
        // them only for an installation this workspace already owns.
        if ($workspace === null && $owner !== null) {
            $current = $this->currentWorkspace();
            if ($current !== null && (int) $current->id === (int) $owner) {
                $workspace = $current;
            }
        }

        if ($workspace === null || ! $this->isWorkspaceAdmin($workspace)) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'La instalación no se ha podido verificar. Vuelve a iniciarla desde Ajustes → GitHub.',
            ]);
        }

        // Never move an installation that already belongs to another
        // workspace: installation ids are guessable.
        if ($owner !== null && (int) $owner !== (int) $workspace->id) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'Esa instalación ya está vinculada a otro espacio de trabajo.',
            ]);
        }

        // Load the installation metadata via the App JWT so we know the
        // org login + repo selection, even before any webhook fires.
        $remote = $this->github->getInstallation((int) $installationId);
        $meta = $this->metaFrom($remote);

        // The nonce only proves the round-trip started here; the
        // installation_id in the URL is attacker-controlled. Adopting a new
        // installation requires the user's linked GitHub account to own it.
        if ($owner === null) {
            $denied = $this->adoptionDenial($remote);
            if ($denied !== null) {
                return redirect('/workspace/github')->withErrors(['github_app' => $denied]);
            }
        }

        $installation = GithubInstallation::query()->updateOrCreate(
            ['installation_id' => $installationId],
            [
                'workspace_id' => $workspace->id,
                'account_login' => $meta['account_login'] ?? 'unknown',
                'account_type' => $meta['account_type'] ?? 'Organization',
                'repository_selection' => $meta['repository_selection'] ?? 'all',
                'suspended_at' => null,
            ],
        );

        // Trigger an initial sync of open PRs synchronously when possible
        // — at this point queues might not be configured for the user.
        try {
            $this->syncInstallation($installation);
        } catch (\Throwable $e) {
            Log::warning('github-app: install callback sync failed', [
                'installation_id' => $installation->installation_id,
                'error' => $e->getMessage(),
            ]);
        }

        return redirect('/workspace/github?status='.urlencode($setupAction === 'install' ? 'installed' : 'updated'));
    }

    public function webhook(Request $request): JsonResponse
    {
        $result = $this->webhook->handle($request);

        if (($result['handled'] ?? false) === false) {
            $reason = (string) ($result['reason'] ?? 'rejected');
            $status = $reason === 'invalid signature' ? 401 : 422;

            return new JsonResponse(['ok' => false, 'reason' => $reason], $status);
        }

        return new JsonResponse(['ok' => true]);
    }

    public function sync(Request $request): RedirectResponse
    {
        $workspace = $this->currentWorkspace();
        if ($workspace === null) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'No hay un espacio de trabajo activo.',
            ]);
        }
        WorkspaceRole::ensureAdmin($workspace, 'Solo los administradores pueden sincronizar con GitHub.');

        $installations = GithubInstallation::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('suspended_at')
            ->get();

        if ($installations->isEmpty()) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'Este espacio de trabajo no tiene instalaciones activas.',
            ]);
        }

        $totals = [
            'repos_synced' => 0,
            'branches_synced' => 0,
            'pulls_synced' => 0,
            'issues_linked' => 0,
        ];
        foreach ($installations as $installation) {
            try {
                $result = $this->syncInstallation($installation);
                foreach ($totals as $key => $_) {
                    $totals[$key] += $result[$key] ?? 0;
                }
            } catch (\Throwable $e) {
                Log::warning('github-app: sync failed', [
                    'installation_id' => $installation->installation_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $query = http_build_query([
            'status' => 'synced',
            'linked' => $totals['issues_linked'],
            'branches' => $totals['branches_synced'],
            'pulls' => $totals['pulls_synced'],
            'repos' => $totals['repos_synced'],
        ]);

        return redirect('/workspace/github?'.$query);
    }

    /**
     * Recover installations that were created on github.com directly
     * (i.e. without going through our /gh/install state-passing flow) by
     * asking the App for the list of all its installations. Unknown ones
     * are attached to the current workspace only when the acting user's
     * linked GitHub account owns them (see adoptionDenial); everything
     * else is left alone, so an admin of one workspace cannot claim
     * another tenant's installation.
     */
    public function reconcile(Request $request): RedirectResponse
    {
        $workspace = $this->currentWorkspace();
        if ($workspace !== null && ! $this->isWorkspaceAdmin($workspace)) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'Solo los administradores pueden recuperar instalaciones.',
            ]);
        }
        if ($workspace === null) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'No hay un espacio de trabajo activo.',
            ]);
        }

        $installations = $this->github->listInstallations();
        if ($installations === null) {
            return redirect('/workspace/github')->withErrors([
                'github_app' => 'La GitHub App no está configurada (falta el app id o la clave privada).',
            ]);
        }

        $attached = 0;
        $refreshed = 0;
        foreach ($installations as $remote) {
            $remoteId = (int) ($remote['id'] ?? 0);
            if ($remoteId === 0) {
                continue;
            }

            $meta = $this->metaFrom($remote);

            $existing = GithubInstallation::query()
                ->where('installation_id', (string) $remoteId)
                ->first();
            if ($existing !== null) {
                // Only this workspace's rows: never touch another tenant's.
                if ((int) $existing->workspace_id !== (int) $workspace->id) {
                    continue;
                }
                // Refresh stale metadata (e.g. installations adopted before
                // the App's private key was available, so they got stuck
                // with 'unknown' / defaults).
                $updates = array_filter(
                    $meta,
                    static fn (?string $value, string $field): bool => $value !== null && $existing->{$field} !== $value,
                    ARRAY_FILTER_USE_BOTH,
                );
                if ($updates !== []) {
                    $existing->forceFill($updates)->save();
                    $refreshed++;
                }

                continue;
            }

            if ($this->adoptionDenial($remote) !== null) {
                continue;
            }

            GithubInstallation::create([
                'workspace_id' => $workspace->id,
                'installation_id' => (string) $remoteId,
                'account_login' => $meta['account_login'] ?? 'unknown',
                'account_type' => $meta['account_type'] ?? 'Organization',
                'repository_selection' => $meta['repository_selection'] ?? 'all',
                'suspended_at' => null,
            ]);
            $attached++;
        }

        return redirect('/workspace/github?status=reconciled&attached='.$attached.'&refreshed='.$refreshed);
    }

    /**
     * Why the acting user may not adopt this installation, or null when
     * they may. We store no user-to-server OAuth token, so the proof is
     * what the App itself can see:
     *   - user account: its numeric id equals the user's linked github_id
     *     (ids survive login renames);
     *   - organization: the linked account (login, confirmed by id) is an
     *     active admin of the org, per GET /orgs/{org}/memberships/{login}
     *     with the installation token (needs the "Organization members:
     *     read" App permission).
     * Fails closed when GitHub cannot be asked.
     *
     * @param  array<string,mixed>|null  $remote  GET /app/installations/{id} payload
     */
    private function adoptionDenial(?array $remote): ?string
    {
        $user = auth()->user();
        $githubId = (string) ($user?->github_id ?? '');
        $githubLogin = (string) ($user?->github_login ?? '');
        if ($githubId === '' || $githubLogin === '') {
            return 'Vincula tu cuenta de GitHub en tu perfil antes de conectar una instalación.';
        }

        $account = is_array($remote['account'] ?? null) ? $remote['account'] : null;
        $remoteId = (int) ($remote['id'] ?? 0);
        if ($account === null || $remoteId === 0) {
            return 'No se ha podido comprobar la instalación en GitHub. Inténtalo de nuevo más tarde.';
        }

        $type = (string) ($account['type'] ?? '');
        if ($type === 'User') {
            return (string) ($account['id'] ?? '') === $githubId
                ? null
                : 'Esa instalación pertenece a otra cuenta de GitHub.';
        }

        $org = (string) ($account['login'] ?? '');
        if ($type === 'Organization' && $org !== ''
            && $this->github->activeOrgRole($remoteId, $org, $githubLogin, $githubId) === 'admin') {
            return null;
        }

        return 'Solo un administrador de la organización en GitHub puede conectar esa instalación.';
    }

    /**
     * @param  array<string,mixed>|null  $remote
     * @return array{account_login:?string,account_type:?string,repository_selection:?string}
     */
    private function metaFrom(?array $remote): array
    {
        $string = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'account_login' => $string($remote['account']['login'] ?? null),
            'account_type' => $string($remote['account']['type'] ?? null),
            'repository_selection' => $string($remote['repository_selection'] ?? null),
        ];
    }

    /**
     * Full backfill: for every repo the installation can see, write a
     * `github_repos` row, then enumerate branches + PRs from the REST
     * API and persist them to `github_branches` /
     * `github_pull_requests` via the ingester helpers. Finally, run
     * `LinkPullRequestAction` so any matched issues get linked the
     * same way as on a webhook delivery.
     *
     * Also opportunistically refreshes the installation row's metadata
     * (account_login / type / repository_selection) — useful when the
     * row was created before the App's private key was available, so
     * the original metadata fetch failed and got persisted as 'unknown'.
     *
     * @return array{repos_synced:int, branches_synced:int, pulls_synced:int, issues_linked:int}
     */
    private function syncInstallation(GithubInstallation $installation): array
    {
        $this->refreshInstallationMeta($installation);

        $reposSynced = 0;
        $branchesSynced = 0;
        $pullsSynced = 0;
        $issuesLinked = 0;

        $repos = $this->github->listRepos((int) $installation->installation_id);

        foreach ($repos as $repoData) {
            $owner = (string) ($repoData['owner']['login'] ?? '');
            $name = (string) ($repoData['name'] ?? '');
            if ($owner === '' || $name === '') {
                continue;
            }

            $repoModel = $this->ingester->upsertRepoFromApi($installation, $repoData);
            if ($repoModel === null) {
                continue;
            }
            $reposSynced++;

            $branches = $this->github->listBranches((int) $installation->installation_id, $owner, $name);
            foreach ($branches as $branchData) {
                $this->ingester->upsertBranchFromApi($repoModel, $branchData);
                $branchesSynced++;
            }

            $pulls = $this->github->listOpenPulls((int) $installation->installation_id, $owner, $name);
            foreach ($pulls as $pull) {
                $this->ingester->upsertPullRequestFromApi($repoModel, $pull);
                $pullsSynced++;
                $issuesLinked += ($this->linkPr)($installation, $pull);
            }
        }

        return [
            'repos_synced' => $reposSynced,
            'branches_synced' => $branchesSynced,
            'pulls_synced' => $pullsSynced,
            'issues_linked' => $issuesLinked,
        ];
    }

    private function refreshInstallationMeta(GithubInstallation $installation): void
    {
        $meta = $this->metaFrom($this->github->getInstallation((int) $installation->installation_id));
        $updates = [];
        if (is_string($meta['account_login']) && $meta['account_login'] !== '' && $meta['account_login'] !== $installation->account_login) {
            $updates['account_login'] = $meta['account_login'];
        }
        if (is_string($meta['account_type']) && $meta['account_type'] !== '' && $meta['account_type'] !== $installation->account_type) {
            $updates['account_type'] = $meta['account_type'];
        }
        if (is_string($meta['repository_selection']) && $meta['repository_selection'] !== '' && $meta['repository_selection'] !== $installation->repository_selection) {
            $updates['repository_selection'] = $meta['repository_selection'];
        }
        if ($updates !== []) {
            $installation->forceFill($updates)->save();
        }
    }

    private function isWorkspaceAdmin(Workspace $workspace): bool
    {
        $role = WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', auth()->id())
            ->value('role');

        return in_array($role, ['owner', 'admin'], true);
    }

    private function currentWorkspace(): ?Workspace
    {
        if (! app()->bound('current.workspace')) {
            return null;
        }
        $workspace = app('current.workspace');

        return $workspace instanceof Workspace ? $workspace : null;
    }
}
