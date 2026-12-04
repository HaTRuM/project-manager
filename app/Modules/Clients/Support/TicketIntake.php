<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\SupportTicket;
use App\Modules\Clients\Models\SupportWidget;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\WorkflowState;
use App\Modules\Workspaces\Models\Workspace;
use App\Support\Palette;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a widget submission into a triage task of the widget's team in
 * the project, labelled "Soporte", with the ticket metadata and files.
 * There is no signed-in user: the task is created on behalf of the
 * project lead (or the workspace owner); the reporter lives on the ticket.
 */
final class TicketIntake
{
    /** Largest screenshot canvas accepted (about 8K × 5K). */
    private const MAX_PIXELS = 40_000_000;

    public const LABEL = 'Soporte';

    private const KIND_TITLES = ['incidencia' => 'Incidencia', 'duda' => 'Duda', 'mejora' => 'Mejora'];

    /**
     * @param  array<string, mixed>  $data  validated fields
     * @param  array{email: string, name: ?string, external_id: ?string}|null  $identity
     * @param  list<UploadedFile>  $files
     */
    public function create(SupportWidget $widget, array $data, ?array $identity, array $files): Issue
    {
        $team = $widget->team;
        $project = Project::query()->withoutGlobalScopes()->findOrFail($widget->project_id);
        $creatorId = $project->lead_user_id
            ?? Workspace::query()->whereKey($widget->workspace_id)->value('owner_user_id');

        $triage = WorkflowState::query()->where('team_id', $team->id)
            ->orderByRaw("CASE type WHEN 'triage' THEN 0 WHEN 'backlog' THEN 1 ELSE 2 END")
            ->orderBy('position')->firstOrFail();

        $stored = [];
        try {
            $issue = DB::transaction(function () use ($widget, $team, $project, $creatorId, $triage, $data, $identity, $files, &$stored): Issue {
                $issue = Issue::query()->create([
                    'workspace_id' => $widget->workspace_id,
                    'team_id' => $team->id,
                    'project_id' => $project->id,
                    'number' => $team->claimNextIssueNumber(),
                    'title' => Str::limit(trim((string) $data['title']), 240, '…'),
                    'description' => $this->description($data),
                    'workflow_state_id' => $triage->id,
                    'priority' => 0,
                    'creator_user_id' => $creatorId,
                ]);

                $label = Label::query()->firstOrCreate(
                    ['team_id' => $team->id, 'name' => self::LABEL],
                    ['color' => Palette::STATE_TRIAGE],
                );
                $issue->labels()->syncWithoutDetaching([$label->id]);

                $ticket = SupportTicket::query()->create([
                    'issue_id' => $issue->id,
                    'support_widget_id' => $widget->id,
                    'kind' => $data['kind'],
                    'reporter_name' => $identity['name'] ?? ($data['name'] ?? null),
                    'reporter_email' => $identity['email'] ?? ($data['email'] ?? null),
                    'reporter_external_id' => $identity['external_id'] ?? null,
                    'verified' => $identity !== null,
                    'page_url' => $data['page_url'] ?? null,
                    'user_agent' => isset($data['user_agent']) ? Str::limit((string) $data['user_agent'], 500, '') : null,
                    'app_version' => $data['app_version'] ?? null,
                    'viewport' => $data['viewport'] ?? null,
                ]);

                foreach ($files as $file) {
                    $path = 'support/'.$ticket->id.'/'.Str::random(32).'.'.$this->extension($file);
                    Storage::disk('local')->put($path, $this->sanitizedBytes($file));
                    $stored[] = $path;
                    $ticket->files()->create([
                        'disk' => 'local',
                        'path' => $path,
                        'original_name' => Str::limit($file->getClientOriginalName(), 200, ''),
                        'mime' => (string) $file->getMimeType(),
                        'size' => (int) $file->getSize(),
                    ]);
                }

                return $issue;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $p) {
                Storage::disk('local')->delete($p);
            }
            throw $e;
        }

        return $issue;
    }

    /** @param array<string, mixed> $data */
    private function description(array $data): string
    {
        $kind = self::KIND_TITLES[$data['kind']] ?? 'Ticket';

        return "**{$kind} recibida desde el widget de soporte.**\n\n".trim((string) ($data['description'] ?? ''));
    }

    /**
     * Re-encodes the image with GD when available: drops EXIF/metadata
     * (location, device) and anything smuggled after the image data.
     */
    private function sanitizedBytes(UploadedFile $file): string
    {
        $raw = (string) file_get_contents($file->getRealPath());
        if (! function_exists('imagecreatefromstring')) {
            return $raw;
        }

        // A few-MB PNG can declare 30000×30000 px and exhaust memory when
        // decoded. Anonymous senders reach this, so refuse huge canvases.
        $size = @getimagesizefromstring($raw);
        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages([
                'screenshots' => 'La captura es demasiado grande. Envía una imagen más pequeña.',
            ]);
        }

        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return $raw;
        }

        ob_start();
        match ($file->getMimeType()) {
            'image/png' => imagepng($img),
            'image/webp' => imagewebp($img, null, 85),
            default => imagejpeg($img, null, 85),
        };
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function extension(UploadedFile $file): string
    {
        return match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }
}
