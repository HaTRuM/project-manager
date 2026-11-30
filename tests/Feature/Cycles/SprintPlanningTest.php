<?php

declare(strict_types=1);

use App\Modules\Cycles\Models\Cycle;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->team = $this->f['team'];
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
});

describe('team sprint settings', function () {
    it('stores duration and start weekday', function () {
        $this->patch('/teams/ENG', ['sprint_length_weeks' => 3, 'sprint_start_weekday' => 3])->assertRedirect();

        $t = $this->team->fresh();
        expect($t->sprint_length_weeks)->toBe(3)->and($t->sprint_start_weekday)->toBe(3);
    });

    it('shows them on the team settings page', function () {
        $this->team->update(['sprint_length_weeks' => 3, 'sprint_start_weekday' => 2]);

        $this->get('/teams/ENG/settings')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('team.sprint_length_weeks', 3)
            ->where('team.sprint_start_weekday', 2));
    });

    it('validates the ranges', function () {
        $this->patch('/teams/ENG', ['sprint_length_weeks' => 9])->assertSessionHasErrors('sprint_length_weeks');
        $this->patch('/teams/ENG', ['sprint_start_weekday' => 0])->assertSessionHasErrors('sprint_start_weekday');
    });
});

describe('creating the next sprint', function () {
    it('computes dates from the team settings when none are given', function () {
        Carbon::setTestNow('2026-12-02 10:00'); // a Wednesday
        $this->team->update(['sprint_length_weeks' => 2, 'sprint_start_weekday' => 1]);

        $this->post('/cycles?team=ENG', [])->assertRedirect();

        $c = Cycle::query()->where('team_id', $this->team->id)->sole();
        expect($c->name)->toBe('Sprint 1')
            ->and($c->starts_at->toDateString())->toBe('2026-12-07') // next Monday
            ->and($c->ends_at->toDateString())->toBe('2026-12-20');
    });

    it('chains after the last sprint', function () {
        $this->team->update(['sprint_length_weeks' => 1, 'sprint_start_weekday' => 1]);
        Cycle::query()->create(['team_id' => $this->team->id, 'name' => 'Sprint 4', 'number' => 4, 'starts_at' => '2026-12-07', 'ends_at' => '2026-12-13']);

        $this->post('/cycles?team=ENG', [])->assertRedirect();

        $c = Cycle::query()->where('team_id', $this->team->id)->where('number', 5)->sole();
        expect($c->starts_at->toDateString())->toBe('2026-12-14')
            ->and($c->ends_at->toDateString())->toBe('2026-12-20');
    });
});

describe('closing a sprint', function () {
    beforeEach(function () {
        $this->team->update(['sprint_length_weeks' => 2, 'sprint_start_weekday' => 1]);
        $this->cycle = Cycle::query()->create(['team_id' => $this->team->id, 'name' => 'Sprint 1', 'number' => 1, 'starts_at' => now()->subWeeks(2), 'ends_at' => now()->subDay()]);
        $s = $this->f['states'];
        $this->done = makeIssue($this->team, $this->f['workspace'], $s['Done'], ['cycle_id' => $this->cycle->id]);
        $this->todo = makeIssue($this->team, $this->f['workspace'], $s['Todo'], ['cycle_id' => $this->cycle->id]);
        $this->wip = makeIssue($this->team, $this->f['workspace'], $s['In Progress'], ['cycle_id' => $this->cycle->id]);
    });

    it('carries unfinished tasks to the next sprint, creating it if needed', function () {
        $this->post('/cycles/1/close?team=ENG', ['carry_to' => 'next'])->assertRedirect();

        $next = Cycle::query()->where('team_id', $this->team->id)->where('number', 2)->sole();
        expect($this->cycle->fresh()->completed_at)->not->toBeNull()
            ->and($this->done->fresh()->cycle_id)->toBe($this->cycle->id)
            ->and($this->todo->fresh()->cycle_id)->toBe($next->id)
            ->and($this->wip->fresh()->cycle_id)->toBe($next->id);
    });

    it('can send unfinished tasks back to the backlog', function () {
        $this->post('/cycles/1/close?team=ENG', ['carry_to' => 'backlog'])->assertRedirect();

        expect($this->todo->fresh()->cycle_id)->toBeNull()
            ->and($this->done->fresh()->cycle_id)->toBe($this->cycle->id);
    });

    it('cannot close a sprint twice', function () {
        $this->post('/cycles/1/close?team=ENG', ['carry_to' => 'backlog']);
        $this->post('/cycles/1/close?team=ENG', ['carry_to' => 'backlog'])->assertStatus(409);
    });
});

it('sends tasks of blocked offer packages to the backlog instead of the next sprint', function () {
    $f = makeOfferFixture();
    sendOffer($f['offer']);
    $f['pkgB']->update(['status' => 'accepted', 'decided_at' => now()]);
    $cycle = Cycle::query()->create(['team_id' => $f['team']->id, 'name' => 'Sprint 1', 'number' => 1, 'starts_at' => now()->subWeeks(2), 'ends_at' => now()->subDay()]);
    $f['child']->update(['cycle_id' => $cycle->id]);
    $f['loose']->update(['cycle_id' => $cycle->id]);

    $this->actingAs($f['user'])->withSession(['current_workspace_id' => $f['workspace']->id])
        ->post('/cycles/1/close?team=ENG', ['carry_to' => 'next'])->assertRedirect();

    expect($f['child']->fresh()->cycle_id)->toBeNull()
        ->and($f['loose']->fresh()->cycle_id)->not->toBeNull()
        ->and($f['loose']->fresh()->cycle_id)->not->toBe($cycle->id);
});
