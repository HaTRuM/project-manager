<?php

declare(strict_types=1);

namespace App\Modules\Agents\Jobs;

use App\Models\User;
use App\Modules\Agents\Support\WebhookTarget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * POSTs an event to an agent's webhook. Signed like Stripe/GitHub:
 * `X-AIMS-Signature: t=<unix>,v1=<hex hmac-sha256 of "<t>.<body>">` with the
 * agent's secret, plus `X-AIMS-Delivery` (unique id) and `X-AIMS-Event`.
 * The body never carries a token: the agent reads details over MCP.
 */
final class DeliverAgentWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** @param  array<string, mixed>  $payload */
    public function __construct(public int $agentId, public string $event, public array $payload) {}

    public function handle(): void
    {
        $agent = User::query()->with('agentProfile')->find($this->agentId);
        $profile = $agent?->agentProfile;
        if ($agent === null || $agent->disabled_at !== null || $profile === null
            || blank($profile->webhook_url) || blank($profile->webhook_secret)) {
            return;
        }

        if (($problem = WebhookTarget::problem($profile->webhook_url)) !== null) {
            Log::warning('Agent webhook refused', ['agent' => $agent->id, 'reason' => $problem]);

            return;
        }

        $body = json_encode([
            'event' => $this->event,
            'agent' => ['id' => $agent->id, 'name' => $agent->name],
            'sent_at' => now()->toIso8601String(),
        ] + $this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $t = (string) time();
        $signature = hash_hmac('sha256', $t.'.'.$body, (string) $profile->webhook_secret);

        Http::withOptions(['allow_redirects' => false])
            ->timeout(8)
            ->connectTimeout(4)
            ->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => 'AIMS-Webhooks/1',
                'X-AIMS-Event' => $this->event,
                'X-AIMS-Delivery' => (string) Str::uuid(),
                'X-AIMS-Signature' => "t={$t},v1={$signature}",
            ])
            ->withBody($body, 'application/json')
            ->post($profile->webhook_url)
            ->throw();
    }
}
