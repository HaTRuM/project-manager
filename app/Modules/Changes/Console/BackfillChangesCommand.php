<?php

declare(strict_types=1);

namespace App\Modules\Changes\Console;

use App\Modules\Integrations\Github\GithubAppService;
use App\Modules\Integrations\Github\GithubEventIngester;
use App\Modules\Integrations\Github\LinkPullRequestAction;
use App\Modules\Integrations\Github\Models\GithubInstallation;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * One-off after connecting GitHub: brings in the pull requests of the last
 * days (open and closed), links them to their issues and queues reading
 * their files, so the change map does not start empty. From then on the
 * webhook keeps it up to date.
 */
final class BackfillChangesCommand extends Command
{
    protected $signature = 'changes:backfill {--days=30 : PRs updated in the last N days}';

    protected $description = 'Import recent pull requests and the files they touch for the change map';

    public function handle(GithubAppService $github, GithubEventIngester $ingester, LinkPullRequestAction $link): int
    {
        if (! $github->isConfigured()) {
            $this->error('La GitHub App no está configurada en este servidor.');

            return self::FAILURE;
        }
        $since = Carbon::now()->subDays(max(1, (int) $this->option('days')));
        $installations = GithubInstallation::query()->whereNull('suspended_at')->get();
        if ($installations->isEmpty()) {
            $this->warn('No hay ninguna instalación de GitHub conectada a un espacio de trabajo.');

            return self::SUCCESS;
        }

        foreach ($installations as $installation) {
            foreach ($github->listRepos((int) $installation->installation_id) as $repoData) {
                $repo = $ingester->upsertRepoFromApi($installation, $repoData);
                if ($repo === null || ! str_contains((string) $repo->full_name, '/')) {
                    continue;
                }
                [$owner, $name] = explode('/', (string) $repo->full_name, 2);
                $count = 0;
                foreach ($github->listRecentPulls((int) $installation->installation_id, $owner, $name) as $pull) {
                    if (Carbon::parse((string) ($pull['updated_at'] ?? 'now'))->lt($since)) {
                        break;
                    }
                    $ingester->upsertPullRequestFromApi($repo, $pull);
                    $link($installation, $pull);
                    $count++;
                }
                $this->line("{$repo->full_name}: {$count} PR");
            }
        }
        $this->info('Listo. La cola lee ahora los ficheros de cada PR.');

        return self::SUCCESS;
    }
}
