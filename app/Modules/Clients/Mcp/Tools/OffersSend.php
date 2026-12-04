<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\OfferSender;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Send a DRAFT offer to the client: it is frozen (no more edits) and every active portal contact of the '
    .'client gets an EMAIL to accept or reject each package. Outward and irreversible, so two steps: a call '
    .'without `confirm: true` sends NOTHING and returns exactly what would be sent and to which addresses '
    .'(or why it cannot be sent yet) — read it back to the user and ask. Only then call again with the exact '
    .'offer number ("2026-001") and `confirm: true`; an offer named by title words is never sent in that '
    .'same call. A client without portal contacts gets no email: invite one with clients-invite.'
)]
class OffersSend extends Tool
{
    use ResolvesWorkspace;
    use WritesOffers;

    public function handle(Request $request, OfferSender $sender): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }

        $validator = Validator::make($request->all(), ['offer' => 'required|string|max:200', 'confirm' => 'sometimes|boolean']);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }

        $reference = trim((string) $request->get('offer'));
        [$offer, $error] = $this->resolveDraftOffer($workspace, $reference);
        if ($offer === null) {
            return Response::error((string) $error);
        }

        try {
            $sender->assertSendable($offer);
        } catch (ValidationException $e) {
            return Response::error("Aún no se puede enviar {$offer->number}: ".collect($e->errors())->flatten()->first());
        }

        $presented = $this->presentOffer($offer);
        $recipients = $sender->recipients($offer)->pluck('email');
        $totals = $presented['totals'];
        $what = "el presupuesto {$offer->number} «{$offer->title}» a {$presented['client']}: "
            .count($presented['packages']).' paquetes ('
            .implode('; ', array_map(fn (array $p): string => $this->describePackage($p), $presented['packages'])).'), '
            .'total '.$this->euros($totals['subtotal_cents']).' más IVA ('.$this->euros($totals['total_cents']).' con IVA)';
        $to = $recipients->isEmpty()
            ? 'El cliente no tiene a nadie con acceso al portal: quedaría marcado como enviado pero NO llegaría ningún email (invita a un contacto con clients-invite).'
            : 'Llegaría un email a: '.$recipients->implode(', ').'.';

        $confirmed = in_array($request->get('confirm'), [true, 1, '1', 'true'], true);
        if (! $confirmed || $reference !== $offer->number) {
            return Response::error(
                "No se ha enviado nada. Se enviaría {$what}. {$to} Después ya no se podrá modificar. "
                ."Confírmalo con el usuario y repite con offer: \"{$offer->number}\" y confirm: true."
            );
        }

        try {
            $notified = $sender->send($offer);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return Response::json([
            'summary' => $notified === 0
                ? "Presupuesto {$offer->number} enviado, pero el cliente no tiene a nadie con acceso al portal: no ha llegado ningún email. Invita a un contacto con clients-invite."
                : "Presupuesto {$offer->number} enviado a {$presented['client']}. Email a: ".$recipients->implode(', ').'.',
            'notified' => $recipients->values()->all(),
            'offer' => $this->presentOffer($offer),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->description('Offer number ("2026-001"). Title words or id only preview.')->required(),
            'confirm' => $schema->boolean()->description('true only after the user confirmed what a first call without it read back.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
