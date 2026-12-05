<?php

declare(strict_types=1);

namespace App\Modules\Changes\Jobs;

use App\Modules\Changes\Models\PullRequestFile;
use App\Modules\Changes\Support\PathClassifier;
use App\Modules\Integrations\Github\GithubAppService;
use App\Modules\Integrations\Github\Models\GithubPullRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Fetches the files a PR touches and replaces what we had for it. */
final class SyncPullRequestFiles implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $pullRequestId) {}

    public function uniqueId(): string
    {
        return (string) $this->pullRequestId;
    }

    public function handle(GithubAppService $github): void
    {
        $pr = GithubPullRequest::query()->with('repo.installation')->find($this->pullRequestId);
        $installation = $pr?->repo?->installation;
        if ($pr === null || $installation === null || ! str_contains((string) $pr->repo->full_name, '/')) {
            return;
        }
        [$owner, $name] = explode('/', (string) $pr->repo->full_name, 2);

        $result = $github->listPullFiles((int) $installation->installation_id, $owner, $name, (int) $pr->number);
        if ($result === null) {
            $this->release(120);

            return;
        }

        $rows = [];
        foreach ($result['files'] as $f) {
            $path = (string) ($f['filename'] ?? '');
            if ($path === '') {
                continue;
            }
            $rows[] = [
                'pull_request_id' => $pr->id,
                'path' => mb_substr($path, 0, 1024),
                'path_hash' => sha1($pr->repo_id.':'.$path),
                'previous_path' => isset($f['previous_filename']) ? mb_substr((string) $f['previous_filename'], 0, 1024) : null,
                'module' => mb_substr(PathClassifier::module($path), 0, 191),
                'status' => mb_substr((string) ($f['status'] ?? 'modified'), 0, 16),
                'additions' => (int) ($f['additions'] ?? 0),
                'deletions' => (int) ($f['deletions'] ?? 0),
                'is_test' => PathClassifier::isTest($path),
                'is_noise' => PathClassifier::isNoise($path),
            ];
        }

        DB::transaction(function () use ($pr, $rows, $result): void {
            PullRequestFile::query()->where('pull_request_id', $pr->id)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                PullRequestFile::query()->insert($chunk);
            }
            $pr->forceFill([
                'files_synced_sha' => $pr->head_sha,
                'files_synced_merged' => (bool) $pr->merged,
                'files_synced_at' => now(),
                'files_truncated' => $result['truncated'],
            ])->save();
        });
    }

    /** Only when there is something new to read: new commits or the merge. */
    public static function needed(GithubPullRequest $pr): bool
    {
        return $pr->files_synced_at === null
            || $pr->files_synced_sha !== $pr->head_sha
            || (bool) $pr->files_synced_merged !== (bool) $pr->merged;
    }
}
