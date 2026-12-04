<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Clients\Support\OfferEditor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Set the team\'s priority in the development plan (the accepted packages, see plan-get). `packages` '
    .'lists packages in the wanted order, first = most urgent: by title words, or by their current '
    .'number in plan-get ("3"). Packages you leave out keep their relative order after the ones you list. '
    .'Dependencies always come first: a package can never be placed before one it depends on, so the '
    .'result may differ from what you asked — the `summary` says so. Returns the new plan.'
)]
class PlanReorder extends Tool
{
    use ResolvesWorkspace;
    use SpeaksClientsDomain;

    public function handle(Request $request, DevelopmentPlan $plan, OfferEditor $editor): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }

        $validator = Validator::make($this->stringLists($request->all(), ['packages']), [
            'packages' => 'required|array|min:1|max:200',
            'packages.*' => 'string|max:255',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }

        $rows = $plan->forWorkspace($workspace)->values();
        if ($rows->isEmpty()) {
            return Response::error('El plan está vacío: aún no hay paquetes aceptados por los clientes.');
        }
        // Numbers are the ones plan-get shows by default: finished packages hidden.
        $visible = $rows->reject(fn (array $r): bool => $r['status'] === 'done')->values();
        $label = fn (array $r): string => "«{$r['title']}» ({$r['offer']['number']}, {$r['client']})";

        $wanted = [];
        foreach ($validator->validated()['packages'] as $reference) {
            $reference = trim($reference);
            if (ctype_digit($reference)) {
                $row = $visible->get((int) $reference - 1);
                if ($row === null) {
                    return Response::error("El plan tiene {$visible->count()} paquetes pendientes; no hay un {$reference}.");
                }
            } else {
                $exact = $rows->filter(fn (array $r): bool => $this->normalizeText($r['title']) === $this->normalizeText($reference));
                $matches = $exact->isNotEmpty() ? $exact : $rows->filter(fn (array $r): bool => $this->matchesWords($r['title'].' '.$r['client'].' '.$r['offer']['number'], $reference));
                if ($matches->count() !== 1) {
                    return Response::error($matches->isEmpty()
                        ? "Ningún paquete del plan coincide con «{$reference}». Plan: ".$visible->map(fn (array $r, int $i): string => ($i + 1).'. '.$label($r))->implode(', ').'.'
                        : "Varios paquetes del plan coinciden con «{$reference}»: ".$matches->map($label)->implode(', ').'. ¿Cuál? Usa su número en plan-get.');
                }
                $row = $matches->first();
            }
            if (in_array($row['id'], $wanted, true)) {
                return Response::error("Has nombrado dos veces {$label($row)}.");
            }
            $wanted[] = $row['id'];
        }

        $rest = $rows->pluck('id')->reject(fn (int $id): bool => in_array($id, $wanted, true))->values()->all();
        $editor->reorderPlan($workspace, [...$wanted, ...$rest]);

        $after = $plan->forWorkspace($workspace)->values();
        $resulting = $after->pluck('id')->filter(fn (int $id): bool => in_array($id, $wanted, true))->values()->all();
        $packages = $after->map(fn (array $r, int $i): array => [
            'order' => $i + 1,
            'id' => $r['id'],
            'title' => $r['title'],
            'client' => $r['client'],
            'offer' => $r['offer']['number'],
            'status' => $r['status'],
            'blocked_reason' => $this->blockedReason($r['blocked_by']),
        ])->all();

        $list = implode('; ', array_map(fn (array $p): string => "{$p['order']}. {$p['title']}", array_slice($packages, 0, 8)));
        $note = $resulting === $wanted ? '' : ' Las dependencias obligan a hacer antes algunos paquetes, así que el orden no es exactamente el pedido.';

        return Response::json([
            'summary' => "Plan reordenado: {$list}.{$note}",
            'packages' => $packages,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'packages' => $schema->array()->items($schema->string())->description('Packages in the wanted order: title words, or their current number in plan-get.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
