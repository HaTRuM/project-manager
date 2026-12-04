<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Widget;

use App\Modules\Clients\Models\SupportTicket;
use App\Modules\Clients\Models\SupportWidget;
use App\Modules\Clients\Support\StaffNotifier;
use App\Modules\Clients\Support\TicketIntake;
use App\Modules\Clients\Support\WidgetIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Public endpoint the embedded widget posts tickets to. Stateless (no
 * session, cookies or CSRF): runs outside the `web` group.
 *
 * The Origin check only stops casual reuse on other sites (it can be
 * forged outside a browser); the real limits are the per-widget/IP rate
 * limit, the honeypot and the size caps.
 */
final class WidgetTicketController
{
    private const PER_IP = 10;      // per widget + IP, per 10 minutes

    private const PER_WIDGET = 300; // per widget, per hour

    public function preflight(Request $request, string $key): Response
    {
        $widget = $this->widget($key);
        $response = response()->noContent();

        if ($widget->allows($request->headers->get('Origin'))) {
            $this->cors($response, (string) $request->headers->get('Origin'));
            $response->headers->set('Access-Control-Allow-Methods', 'POST, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept');
            $response->headers->set('Access-Control-Max-Age', '600');
        }
        $response->headers->set('Vary', 'Origin');

        return $response;
    }

    public function store(Request $request, string $key, TicketIntake $intake, StaffNotifier $notifier): JsonResponse
    {
        $widget = $this->widget($key);
        $origin = (string) $request->headers->get('Origin');
        if (! $widget->allows($origin)) {
            return new JsonResponse(['message' => 'Origen no permitido.'], 403, ['Vary' => 'Origin']);
        }

        $ipKey = 'widget:'.$widget->id.':'.$request->ip();
        $wKey = 'widget:'.$widget->id;
        if (RateLimiter::tooManyAttempts($ipKey, self::PER_IP) || RateLimiter::tooManyAttempts($wKey, self::PER_WIDGET)) {
            return $this->cors(new JsonResponse(['message' => 'Demasiados envíos. Inténtalo dentro de un rato.'], 429), $origin);
        }
        RateLimiter::hit($ipKey, 600);
        RateLimiter::hit($wKey, 3600);

        // Honeypot: bots fill every field. Pretend success, store nothing.
        if (trim((string) $request->input('website', '')) !== '') {
            return $this->cors(new JsonResponse(['identifier' => null], 201), $origin);
        }

        $hasIdentity = trim((string) $request->input('identity', '')) !== '';
        $validator = Validator::make($request->all(), [
            'kind' => ['required', Rule::in(SupportTicket::KINDS)],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:10000'],
            'name' => [$hasIdentity ? 'nullable' : 'required', 'string', 'max:120'],
            'email' => [$hasIdentity ? 'nullable' : 'required', 'email', 'max:255'],
            'identity' => ['nullable', 'string', 'max:4096'],
            'page_url' => ['nullable', 'string', 'max:2048'],
            'user_agent' => ['nullable', 'string', 'max:500'],
            'app_version' => ['nullable', 'string', 'max:64'],
            'viewport' => ['nullable', 'string', 'max:32'],
            'screenshots' => ['nullable', 'array', 'max:3'],
            // mimetypes uses the server-side guess (fileinfo), not the client's claim.
            'screenshots.*' => ['file', 'mimetypes:image/png,image/jpeg,image/webp', 'max:5120'],
        ], [], [
            'kind' => 'tipo', 'title' => 'asunto', 'description' => 'descripción',
            'name' => 'nombre', 'screenshots' => 'capturas', 'screenshots.*' => 'captura', 'identity' => 'identidad',
        ]);

        $identity = null;
        $validator->after(function ($v) use ($request, $hasIdentity, $widget, &$identity): void {
            if ($hasIdentity) {
                $identity = WidgetIdentity::verify((string) $request->input('identity'), (string) $widget->secret);
                if ($identity === null) {
                    $v->errors()->add('identity', 'La identidad firmada no es válida o ha caducado.');
                }
            }
        });

        try {
            $data = $validator->validate();
        } catch (ValidationException $e) {
            return $this->cors(new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors()], 422), $origin);
        }

        $files = array_values(array_filter((array) $request->file('screenshots', [])));
        try {
            $issue = $intake->create($widget, $data, $identity, $files);
        } catch (ValidationException $e) {
            return $this->cors(new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors()], 422), $origin);
        }
        $notifier->ticketReceived($issue, $widget);

        return $this->cors(new JsonResponse(['identifier' => $issue->identifier()], 201), $origin);
    }

    private function widget(string $key): SupportWidget
    {
        return SupportWidget::query()->where('public_key', $key)->where('enabled', true)->first()
            ?? abort(404);
    }

    /** @template T of \Symfony\Component\HttpFoundation\Response @param T $r @return T */
    private function cors($r, string $origin)
    {
        $r->headers->set('Access-Control-Allow-Origin', $origin);
        $r->headers->set('Vary', 'Origin');

        return $r;
    }
}
