<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Cycles\Models\CycleResource;
use App\Modules\Issues\Models\IssueResource;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Attachments are private: they are stored off the public disk and only
 * downloaded through /files/{kind}/{id}, by members of the owning
 * workspace, as a forced, sandboxed download. An uploaded .html or .svg
 * must never run on AIMS's own origin.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $a = makeWorkspaceFixture();
    $this->user = $a['user'];
    $this->workspace = $a['workspace'];
    $this->issue = makeIssue($a['team'], $a['workspace'], $a['states']['Backlog']);
    $this->project = Project::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->cycle = Cycle::factory()->create(['team_id' => $a['team']->id, 'number' => 1]);

    $this->as = fn (User $u) => $this->actingAs($u)
        ->withSession(['current_workspace_id' => $this->workspace->id]);

    $this->evil = fn () => UploadedFile::fake()->createWithContent(
        'x.html',
        '<script>fetch("/settings/developer/tokens",{method:"POST"})</script>',
    );
});

it('keeps an uploaded HTML file off the public disk and serves it only as a sandboxed download', function () {
    ($this->as)($this->user)->post(route('issues.resources.store', ['identifier' => 'ENG-1']), [
        'type' => 'file',
        'file' => ($this->evil)(),
    ])->assertSessionHasNoErrors();

    $resource = IssueResource::query()->where('issue_id', $this->issue->id)->firstOrFail();
    $media = $resource->getFirstMedia('attachment');

    expect($media->disk)->toBe('local')
        ->and(Storage::disk('public')->allFiles())->toBeEmpty();

    $response = ($this->as)($this->user)->get(route('resource-files.show', ['kind' => 'issue', 'resource' => $resource->id]));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/octet-stream')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', 'sandbox');
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('hides attachments from guests and from people outside the workspace', function (string $kind) {
    $row = match ($kind) {
        'issue' => IssueResource::create(['issue_id' => $this->issue->id, 'type' => 'file', 'name' => 'a.pdf']),
        'project' => ProjectResource::create(['project_id' => $this->project->id, 'type' => 'file', 'name' => 'a.pdf']),
        'cycle' => CycleResource::create(['cycle_id' => $this->cycle->id, 'type' => 'file', 'name' => 'a.pdf']),
    };
    $row->addMedia(UploadedFile::fake()->create('a.pdf', 4, 'application/pdf'))->toMediaCollection('attachment', 'local');
    $url = route('resource-files.show', ['kind' => $kind, 'resource' => $row->id]);

    $this->get($url)->assertRedirect('/login');

    ($this->as)($this->user)->get($url)->assertOk();

    $stranger = makeWorkspaceFixture()['user'];
    expect($this->actingAs($stranger)->get($url)->status())->toBeIn([403, 404]);
})->with(['issue', 'project', 'cycle']);

it('links file resources to the guarded download in the issue page', function () {
    ($this->as)($this->user)->post(route('issues.resources.store', ['identifier' => 'ENG-1']), [
        'type' => 'file',
        'file' => UploadedFile::fake()->create('notes.pdf', 12, 'application/pdf'),
    ]);
    $resource = IssueResource::query()->where('issue_id', $this->issue->id)->firstOrFail();

    ($this->as)($this->user)->get('/issues/ENG-1')
        ->assertInertia(fn ($page) => $page->where(
            'issue.resources.0.url',
            route('resource-files.show', ['kind' => 'issue', 'resource' => $resource->id]),
        ));
});

it('only accepts http and https links', function (string $url) {
    ($this->as)($this->user)->post(route('issues.resources.store', ['identifier' => 'ENG-1']), [
        'type' => 'link', 'name' => 'x', 'url' => $url,
    ])->assertSessionHasErrors('url');
})->with(['file:///etc/passwd', 'data://text/html,<script>alert(1)</script>', 'ms-word:ofe|u|https://evil.example/x.doc']);
