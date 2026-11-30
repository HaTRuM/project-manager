<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Issues\Mcp\Tools\IssuesCreate;
use App\Modules\Issues\Models\Issue;
use App\Modules\Teams\Models\Team;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;

/*
 * Issue numbers come from teams.issue_counter. The bump must be a single
 * atomic `issue_counter = issue_counter + 1` in the database, never a
 * read-modify-write of the PHP model, or two concurrent creates can claim
 * the same number.
 */

beforeEach(function () {
    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];
    $this->team = $fix['team'];
});

/** Captures every UPDATE on teams issued while $fn runs. */
function captureTeamUpdates(Closure $fn): array
{
    $updates = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$updates): void {
        if (preg_match('/^update\s+"?teams"?/i', $q->sql) === 1) {
            $updates[] = $q->sql;
        }
    });
    $fn();

    return $updates;
}

it('numbers web-created issues sequentially and uniquely', function () {
    foreach (range(1, 5) as $i) {
        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->post(route('issues.store'), ['team_key' => 'ENG', 'title' => "n{$i}"])
            ->assertRedirect(route('issues.show', ['identifier' => "ENG-{$i}"]));
    }

    $numbers = Issue::where('team_id', $this->team->id)->orderBy('number')->pluck('number')->all();
    expect($numbers)->toBe([1, 2, 3, 4, 5])
        ->and($this->team->fresh()->issue_counter)->toBe(5);
});

it('continues from the stored counter even when the team was loaded earlier', function () {
    // Another process bumped the counter after this request loaded the team.
    Team::withoutGlobalScopes()->whereKey($this->team->id)->update(['issue_counter' => 41]);

    expect($this->team->claimNextIssueNumber())->toBe(42)
        ->and($this->team->claimNextIssueNumber())->toBe(43)
        ->and($this->team->issue_counter)->toBe(43)
        ->and($this->team->fresh()->issue_counter)->toBe(43);
});

it('bumps the counter atomically in SQL from the web controller', function () {
    $updates = captureTeamUpdates(function () {
        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->post(route('issues.store'), ['team_key' => 'ENG', 'title' => 'atomic'])
            ->assertRedirect();
    });

    expect($updates)->toHaveCount(1)
        ->and($updates[0])->toMatch('/"?issue_counter"?\s*=\s*"?issue_counter"?\s*\+\s*1/');
});

it('bumps the counter atomically in SQL from the MCP issues-create tool', function () {
    $updates = captureTeamUpdates(function () {
        AimsServer::actingAs($this->user)->tool(IssuesCreate::class, [
            'team_key' => 'ENG',
            'title' => 'mcp atomic',
            'skip_plan' => true,
            'skip_scrum' => true,
        ])->assertOk();
    });

    expect($updates)->toHaveCount(1)
        ->and($updates[0])->toMatch('/"?issue_counter"?\s*=\s*"?issue_counter"?\s*\+\s*1/')
        ->and(Issue::where('title', 'mcp atomic')->value('number'))->toBe(1);
});
