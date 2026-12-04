<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Modules\Review\Models\Delivery;

final class DeliveryPresenter
{
    /** @return array<string, mixed> */
    public static function present(Delivery $d, bool $withMedia = true): array
    {
        $criteria = collect($d->issue ? Criteria::of($d->issue) : [])->keyBy('id');

        return [
            'id' => $d->id,
            'status' => $d->status,
            'summary' => $d->summary,
            'preview_url' => $d->preview_url,
            'submitted_by' => $d->submitter ? ['id' => $d->submitter->id, 'name' => $d->submitter->name, 'is_agent' => (bool) $d->submitter->is_agent] : null,
            'submitted_at' => $d->created_at?->toIso8601String(),
            'evidence' => collect($d->evidence ?? [])->map(fn (array $e): array => $e + [
                'criterion' => $criteria->get($e['criterion_id'])['text'] ?? '(criterio eliminado)',
            ])->values()->all(),
            'decided_by' => $d->decider?->name,
            'decided_at' => $d->decided_at?->toIso8601String(),
            'feedback' => $d->feedback,
            'shared_with_client' => (bool) $d->shared_with_client,
            'client_verdict' => $d->client_verdict,
            'client_note' => $d->client_note,
            'media' => $withMedia ? EvidenceMedia::present($d) : [],
        ];
    }
}
