<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Issues\Models\Issue;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'One offer (presupuesto) with its packages: title, price and lead time, the client\'s decision '
    .'(pending | accepted | rejected), the packages it depends on, task progress and — for accepted '
    .'packages — the development plan status (ready | in_progress | blocked | done) with the reason when '
    .'blocked. Totals in cents: subtotal, VAT, total and accepted. Find it by `offer`: its number '
    .'("2026-001"), words of its title, or its id. Starts with a short Spanish `summary` to read aloud.'
)]
class OffersGet extends Tool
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
            'offer' => 'required|string|max:200',
        ])->validate();

        [$offer, $error] = $this->resolveOffer($workspace, (string) $data['offer']);
        if ($offer === null) {
            return Response::error((string) $error);
        }

        $offer->load([
            'client' => fn ($q) => $q->withoutGlobalScopes(),
            'project' => fn ($q) => $q->withoutGlobalScopes(),
            'packages.dependencies',
            'packages.issues.workflowState',
        ]);

        $plan = app(DevelopmentPlan::class)->forWorkspace($workspace)->keyBy('id');

        $packages = $offer->packages->map(function (OfferPackage $p) use ($plan): array {
            $planRow = $plan->get($p->id);

            return [
                'id' => $p->id,
                'title' => $p->title,
                'price_cents' => $p->price_cents,
                'lead_time_days' => $p->lead_time_days,
                'status' => $p->status,
                'decided_at' => $p->decided_at?->toDateString(),
                'depends_on' => $p->dependencies->pluck('title')->values()->all(),
                'tasks' => [
                    'total' => $p->issues->whereNull('deleted_at')->count(),
                    'completed' => $p->issues->filter(fn (Issue $i): bool => $i->deleted_at === null && $i->workflowState?->type === 'completed')->count(),
                ],
                'plan_status' => $planRow['status'] ?? null,
                'blocked_reason' => $planRow === null ? null : $this->blockedReason($planRow['blocked_by']),
            ];
        })->values();

        $subtotal = (int) $offer->packages->sum('price_cents');
        $vat = (int) $offer->packages->sum(fn (OfferPackage $p) => $p->vatCents($offer->vat_rate));
        $accepted = (int) $offer->packages->where('status', OfferPackage::ACCEPTED)->sum('price_cents');
        $status = $this->offerStatus($offer);

        $packageLines = $packages->map(fn (array $p): string => "{$p['title']}, ".$this->euros($p['price_cents'])
            .($p['lead_time_days'] ? ", {$p['lead_time_days']} días" : '')
            .', '.$this->packageStatusLabel($p['status'])
            .($p['plan_status'] !== null && $p['plan_status'] !== 'ready' ? ' y '.$this->packageStatusLabel($p['plan_status']) : '')
        )->implode('; ');

        $summary = "Presupuesto {$offer->number} «{$offer->title}» de {$offer->client?->displayName()}, "
            .$this->offerStatusLabel($status).'. '
            .'Total '.$this->euros($subtotal).' más IVA ('.$this->euros($subtotal + $vat).' con IVA)'
            .($accepted > 0 ? ', aceptado '.$this->euros($accepted) : '').'. '
            .($packageLines !== '' ? "Paquetes: {$packageLines}." : 'Sin paquetes.');

        return Response::json([
            'summary' => $summary,
            'offer' => [
                'id' => $offer->id,
                'number' => $offer->number,
                'title' => $offer->title,
                'client' => $offer->client?->displayName(),
                'project' => $offer->project?->name,
                'status' => $status,
                'sent_at' => $offer->sent_at?->toDateString(),
                'valid_until' => $offer->valid_until?->toDateString(),
                'vat_rate' => $offer->vat_rate,
                'totals' => [
                    'subtotal_cents' => $subtotal,
                    'vat_cents' => $vat,
                    'total_cents' => $subtotal + $vat,
                    'accepted_cents' => $accepted,
                ],
                'packages' => $packages->all(),
                'url' => '/offers/'.$offer->id,
            ],
        ]);
    }

    /** @return array{0: ?Offer, 1: ?string} */
    private function resolveOffer(Workspace $workspace, string $reference): array
    {
        $reference = trim($reference);
        $offers = Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->with(['client' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderByDesc('number')
            ->get();

        $exact = $offers->first(fn (Offer $o): bool => $o->number === $reference
            || (ctype_digit($reference) && $o->id === (int) $reference));
        if ($exact !== null) {
            return [$exact, null];
        }

        // "presupuesto 1 de 2026", "001": the number's digits in any order of speech.
        $digits = preg_replace('/\D+/', '', $reference) ?? '';
        $matches = $offers->filter(fn (Offer $o): bool => $this->matchesWords($o->title.' '.$o->number, $reference)
            || ($digits !== '' && strlen($digits) >= 3 && str_ends_with(str_replace('-', '', $o->number), $digits)));

        if ($matches->count() === 1) {
            return [$matches->first(), null];
        }
        if ($matches->isEmpty()) {
            return [null, "Ningún presupuesto coincide con «{$reference}». Usa offers-list para ver los números."];
        }

        $list = $matches->take(5)->map(fn (Offer $o): string => "{$o->number} «{$o->title}» ({$o->client?->displayName()})")->implode(', ');

        return [null, "Varios presupuestos coinciden con «{$reference}»: {$list}. ¿Cuál? Repite con su número."];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->required()->description('Offer number ("2026-001"), words of its title, or its id.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
