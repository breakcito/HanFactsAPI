<?php

namespace App\Jobs;

use App\Models\Despatch;
use App\Models\Document;
use App\Models\WebhookDelivery;
use App\Services\InternLogService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendWebhookJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Document|Despatch $document,
        public string $event,
        public ?string $deliveryId = null
    ) {
        $this->onQueue('webhooks');
    }

    public function handle(): void
    {
        $this->document->loadMissing(['company']);
        $company = $this->document->company;

        if (empty($company->webhook_url)) {
            if ($this->deliveryId) {
                WebhookDelivery::whereKey($this->deliveryId)->update([
                    'status' => 'failed',
                    'response_code' => 0,
                    'response_body' => 'La empresa no tiene webhook_url configurado.',
                ]);
            }

            return;
        }

        $baseUrl = rtrim(config('app.url', 'http://localhost'), '/');
        $isDespatch = $this->document instanceof Despatch;
        $urlSegment = $isDespatch ? 'despatches' : 'documents';

        $payload = [
            'event' => $this->event,
            'timestamp' => now()->toISOString(),
            'data' => [
                'id' => $this->document->id,
                'external_id' => $this->document->external_id,
                'document_type' => $this->document->type_code,
                'series' => $this->document->series,
                'correlative' => $this->document->correlative,
                'status' => $this->document->status,
                'sunat' => [
                    'code' => $this->document->sunat_code ?? ($this->document->status === 'accepted' ? '0' : null),
                    'description' => $this->document->sunat_description ?? '',
                ],
                'hash' => $this->document->hash,
                'links' => [
                    'xml' => "{$baseUrl}/api/v1/{$urlSegment}/{$this->document->id}/xml",
                    'cdr' => "{$baseUrl}/api/v1/{$urlSegment}/{$this->document->id}/cdr",
                    'pdf' => "{$baseUrl}/api/v1/{$urlSegment}/{$this->document->id}/pdf",
                ],
            ],
        ];

        $bodyRaw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $secret = $company->webhook_secret ?? '';
        $signature = 'sha256='.hash_hmac('sha256', $bodyRaw ?: '', $secret);

        $delivery = $this->deliveryId ? WebhookDelivery::find($this->deliveryId) : null;

        if ($delivery) {
            $delivery->update([
                'payload' => $payload,
                'status' => 'pending',
            ]);
        } else {
            $delivery = WebhookDelivery::create([
                'company_id' => $company->id,
                'document_id' => $isDespatch ? null : $this->document->id,
                'despatch_id' => $isDespatch ? $this->document->id : null,
                'event' => $this->event,
                'payload' => $payload,
                'status' => 'pending',
                'attempts' => 1,
            ]);
        }

        $start = hrtime(true);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'X-Haniafacs-Signature' => $signature,
                'X-Haniafacs-Event' => $this->event,
            ])->timeout(10)->withBody($bodyRaw ?: '', 'application/json')->post($company->webhook_url);

            $delivery->update([
                'response_code' => $response->status(),
                'response_body' => substr($response->body(), 0, 1000),
                'status' => $response->successful() ? 'delivered' : 'failed',
            ]);

            InternLogService::log([
                'level' => $response->successful() ? 'info' : 'warning',
                'channel' => 'webhook',
                'event' => $response->successful() ? 'webhook.delivered' : 'webhook.failed',
                'message' => "Webhook {$this->event} para {$this->document->getDocumentNumber()} -> HTTP {$response->status()}",
                'company_id' => $company->id,
                'document_number' => $this->document->getDocumentNumber(),
                'status_code' => $response->status(),
                'duration_ms' => (hrtime(true) - $start) / 1_000_000,
                'context' => [
                    'event' => $this->event,
                    'webhook_url' => $company->webhook_url,
                    'delivery_id' => $delivery->id,
                ],
            ]);
        } catch (Throwable $e) {
            Log::warning("Fallo al entregar webhook a {$company->webhook_url}: {$e->getMessage()}");
            $delivery->update([
                'response_code' => 0,
                'response_body' => $e->getMessage(),
                'status' => 'failed',
            ]);

            InternLogService::log([
                'level' => 'error',
                'channel' => 'webhook',
                'event' => 'webhook.failed',
                'message' => "Excepción enviando webhook {$this->event}: {$e->getMessage()}",
                'company_id' => $company->id,
                'document_number' => $this->document->getDocumentNumber(),
                'status_code' => 0,
                'duration_ms' => (hrtime(true) - $start) / 1_000_000,
                'context' => [
                    'event' => $this->event,
                    'webhook_url' => $company->webhook_url,
                    'delivery_id' => $delivery->id,
                    'exception' => $e,
                ],
            ]);
        }
    }
}
