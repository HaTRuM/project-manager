<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'List offers (presupuestos) sent or drafted for clients, newest first: number (e.g. 2026-001), title, '
    .'client, status (draft | sent = open for the client\'s decisions | expired), amounts in cents before '
    .'and after VAT, the accepted amount, and how many packages are pending, accepted or rejected. '
    .'Filter by `client` (words of the name) and `status`. Starts with a short Spanish `summary` to read '
    .'aloud. Call offers-get with the number for the packages.'
)]
class OffersList extends Tool
{
    use ResolvesWorkspace;
    use SpeaksClientsDomain;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'client' => 'nullable|string|max:200',
            'status' => 'nullable|string|in:draft,sent,expired,all',
            'limit' => 'nullable|integer|min:1|max:50',
        ])->validate();

        $query = Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->with(['client' => fn ($q) => $q->withoutGlobalScopes(), 'packages:id,offer_id,price_cents,status'])
            ->orderByDesc('number');

        $clientName = null;
        if (trim((string) ($data['client'] ?? '')) !== '') {
            [$client, $error] = $this->resolveClient($workspace, (string) $data['client']);
            if ($client === null) {
                return Response::error((string) $error);
            }
            $query->where('client_id', $client->id);
            $clientName = $client->displayName();
        }

        $status = $data['status'] ?? 'all';
        $rows = $query->get()
            ->map(fn (Offer $o): array => $this->row($o))
            ->when($status !== 'all', fn ($c) => $c->where('status', $status))
            ->take($data['limit'] ?? 20)
            ->values()
            ->all();

        return Response::json([
            'summary' => $this->summary($rows, $clientName),
            'count' => count($rows),
            'offers' => $rows,
        ]);
    }

    /** @return array<string, mixed> */
    private function row(Offer $o): array
    {
        $subtotal = (int) $o->packages->sum('price_cents');
        $vat = (int) $o->packages->sum(fn (OfferPackage $p) => $p->vatCents($o->vat_rate));

        return [
            'id' => $o->id,
            'number' => $o->number,
            'title' => $o->title,
            'client' => $o->client?->displayName(),
            'status' => $this->offerStatus($o),
            'sent_at' => $o->sent_at?->toDateString(),
            'valid_until' => $o->valid_until?->toDateString(),
            'vat_rate' => $o->vat_rate,
            'subtotal_cents' => $subtotal,
            'total_cents' => $subtotal + $vat,
            'accepted_cents' => (int) $o->packages->where('status', OfferPackage::ACCEPTED)->sum('price_cents'),
            'counts' => [
                'pending' => $o->packages->where('status', OfferPackage::PENDING)->count(),
                'accepted' => $o->packages->where('status', OfferPackage::ACCEPTED)->count(),
                'rejected' => $o->packages->where('status', OfferPackage::REJECTED)->count(),
            ],
        ];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function summary(array $rows, ?string $clientName): string
    {
        $for = $clientName !== null ? " para {$clientName}" : '';
        if ($rows === []) {
            return "No hay presupuestos{$for}.";
        }

        $lines = array_map(function (array $r): string {
            $c = $r['counts'];
            $decisions = array_filter([
                $c['accepted'] > 0 ? "{$c['accepted']} aceptado".($c['accepted'] > 1 ? 's' : '') : null,
                $c['pending'] > 0 ? "{$c['pending']} pendiente".($c['pending'] > 1 ? 's' : '') : null,
                $c['rejected'] > 0 ? "{$c['rejected']} rechazado".($c['rejected'] > 1 ? 's' : '') : null,
            ]);

            return "{$r['number']} «{$r['title']}» de {$r['client']}: {$this->offerStatusLabel($r['status'])}, "
                .$this->euros($r['subtotal_cents']).' más IVA'
                .($decisions !== [] ? ', paquetes: '.implode(', ', $decisions) : '');
        }, array_slice($rows, 0, 5));

        $count = count($rows) === 1 ? '1 presupuesto' : count($rows).' presupuestos';
        $more = count($rows) > 5 ? ' Y '.(count($rows) - 5).' más.' : '';

        return "{$count}{$for}. ".implode('. ', $lines).'.'.$more;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->string()->description('Words of the client name (accents ignored), or its id.'),
            'status' => $schema->string()->enum(['draft', 'sent', 'expired', 'all'])->description('Default all.'),
            'limit' => $schema->integer()->description('Max offers (default 20, max 50).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
