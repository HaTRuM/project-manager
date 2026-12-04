<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared helpers for the clients-domain MCP tools: resolving what a person
 * says ("la clínica", "el presupuesto 2026-001") into rows of the bound
 * workspace, and phrasing amounts and states the way they are read aloud.
 *
 * Every query here filters by workspace_id explicitly: OfferPackage has no
 * workspace scope of its own.
 */
trait SpeaksClientsDomain
{
    /** "1.700 €", "1.700,50 €" — es-ES, no decimals when they are zero. */
    protected function euros(int $cents): string
    {
        $decimals = $cents % 100 === 0 ? 0 : 2;

        return number_format($cents / 100, $decimals, ',', '.').' €';
    }

    protected function normalizeText(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }

    /** True when every word of `$needle` appears in `$haystack` (case and accents ignored). */
    protected function matchesWords(string $haystack, string $needle): bool
    {
        $haystack = $this->normalizeText($haystack);
        $words = preg_split('/[^a-z0-9]+/', $this->normalizeText($needle), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return $words !== [];
    }

    /** @return Collection<int, Client> */
    protected function workspaceClients(Workspace $workspace, bool $includeArchived = false): Collection
    {
        return Client::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('id')
            ->get();
    }

    /**
     * A client by id or by words of its name or email.
     *
     * @return array{0: ?Client, 1: ?string}
     */
    protected function resolveClient(Workspace $workspace, string $reference): array
    {
        $reference = trim($reference);
        $clients = $this->workspaceClients($workspace, includeArchived: true);

        if (ctype_digit($reference) && ($byId = $clients->firstWhere('id', (int) $reference)) !== null) {
            return [$byId, null];
        }

        $matches = $clients->filter(fn (Client $c): bool => $this->matchesWords($c->displayName().' '.$c->email, $reference));
        $active = $matches->whereNull('archived_at');
        if ($active->count() === 1) {
            return [$active->first(), null];
        }
        if ($matches->count() === 1) {
            return [$matches->first(), null];
        }

        if ($matches->isEmpty()) {
            return [null, "Ningún cliente coincide con «{$reference}». Usa clients-list para ver los nombres."];
        }

        $names = ($active->isNotEmpty() ? $active : $matches)->map(fn (Client $c): string => $c->displayName())->implode(', ');

        return [null, "Varios clientes coinciden con «{$reference}»: {$names}. ¿Cuál?"];
    }

    /**
     * An offer by number ("2026-001"), id, or words of its title.
     *
     * @return array{0: ?Offer, 1: ?string}
     */
    protected function resolveOffer(Workspace $workspace, string $reference): array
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

    /**
     * LLMs send positions as numbers ("depends_on": [1]): list items become strings.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    protected function stringLists(array $input, array $keys): array
    {
        foreach ($keys as $key) {
            if (is_array($input[$key] ?? null)) {
                $input[$key] = array_map(fn ($v) => is_int($v) || is_float($v) ? (string) $v : $v, $input[$key]);
            }
        }

        return $input;
    }

    /** draft | sent | expired */
    protected function offerStatus(Offer $offer): string
    {
        return match (true) {
            $offer->isDraft() => 'draft',
            $offer->isOpen() => 'sent',
            default => 'expired',
        };
    }

    protected function offerStatusLabel(string $status): string
    {
        return match ($status) {
            'draft' => 'borrador',
            'sent' => 'enviado',
            default => 'caducado',
        };
    }

    protected function packageStatusLabel(string $status): string
    {
        return match ($status) {
            OfferPackage::PENDING => 'pendiente',
            OfferPackage::ACCEPTED => 'aceptado',
            OfferPackage::REJECTED => 'rechazado',
            // Development plan states.
            'ready' => 'listo para empezar',
            'in_progress' => 'en curso',
            'blocked' => 'bloqueado',
            'done' => 'terminado',
            default => $status,
        };
    }

    /**
     * Why a plan package is blocked, phrased like PackageGate does.
     *
     * @param  array<int, array{title: string, status: string}>  $blockers
     */
    protected function blockedReason(array $blockers): ?string
    {
        if ($blockers === []) {
            return null;
        }

        return collect($blockers)
            ->map(fn (array $b): string => "depende de «{$b['title']}», que "
                .($b['status'] === OfferPackage::ACCEPTED ? 'aún no está terminado' : 'el cliente aún no ha aceptado'))
            ->implode('; ');
    }
}
