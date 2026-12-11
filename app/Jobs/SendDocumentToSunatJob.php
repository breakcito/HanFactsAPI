<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\Greenter\GreenterService;
use App\Services\InternLogService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SendDocumentToSunatJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Document $document
    ) {
        $this->onQueue('sunat');
    }

    public function handle(GreenterService $greenterService): void
    {
        $this->document->loadMissing(['company']);

        if (in_array($this->document->status, ['accepted', 'voided'], true)) {
            return;
        }

        $disk = config('factos.storage_disk', 'local');

        $signedXml = $this->document->xml_content;
        if (! $signedXml) {
            if ($this->document->xml_path && Storage::disk($disk)->exists($this->document->xml_path)) {
                $signedXml = Storage::disk($disk)->get($this->document->xml_path);
            } else {
                Log::error("Signed XML not found for document {$this->document->id}");
                $this->document->update([
                    'status' => 'failed',
                    'sunat_description' => 'Archivo XML firmado no encontrado para el envío.',
                ]);

                InternLogService::log([
                    'level' => 'error',
                    'channel' => 'sunat',
                    'event' => 'document.xml_missing',
                    'message' => "XML firmado no encontrado para {$this->document->getDocumentNumber()}.",
                    'company_id' => $this->document->company_id,
                    'document_number' => $this->document->getDocumentNumber(),
                ]);

                return;
            }
        }

        $start = hrtime(true);

        try {
            // Send signed XML directly to SUNAT (Idempotent - never re-signs)
            $result = $greenterService->sendSignedXml($this->document, $signedXml);
            $durationMs = (hrtime(true) - $start) / 1_000_000;

            if ($result->isSuccess()) {
                // CDR received from SUNAT
                $cdrZip = $result->getCdrZip();
                $cdrPath = $cdrZip ? $greenterService->saveCdr($this->document, $cdrZip) : null;
                $cdrResponse = $result->getCdrResponse();

                $code = $cdrResponse ? (string) $cdrResponse->getCode() : '0';
                $description = $cdrResponse?->getDescription() ?? 'Aceptado por SUNAT.';
                $notes = $cdrResponse?->getNotes() ?? [];

                $this->document->cdr_path = $cdrPath;
                if ($cdrZip) {
                    $this->document->cdr_content = base64_encode($cdrZip);
                }
                $this->document->sunat_code = $code;
                $this->document->sunat_description = $description;
                $this->document->sunat_notes = $notes;

                if ($code === '0') {
                    // Document ACCEPTED by SUNAT
                    $this->document->status = 'accepted';
                    $this->document->save();

                    InternLogService::log([
                        'level' => 'info',
                        'channel' => 'sunat',
                        'event' => 'document.sunat_accepted',
                        'message' => "Comprobante {$this->document->getDocumentNumber()} aceptado por SUNAT.",
                        'company_id' => $this->document->company_id,
                        'document_number' => $this->document->getDocumentNumber(),
                        'duration_ms' => $durationMs,
                        'context' => [
                            'sunat_code' => $code,
                            'sunat_description' => $description,
                            'sunat_notes' => $notes,
                        ],
                    ]);

                    SendWebhookJob::dispatch($this->document, 'document.accepted')->onQueue('webhooks');
                    SendInvoiceEmailJob::dispatch($this->document)->onQueue('emails');
                } elseif ((int) $code >= 2000) {
                    // Document REJECTED by SUNAT
                    $this->document->status = 'rejected';
                    $this->document->save();

                    InternLogService::log([
                        'level' => 'warning',
                        'channel' => 'sunat',
                        'event' => 'document.sunat_rejected',
                        'message' => "Comprobante {$this->document->getDocumentNumber()} rechazado por SUNAT ({$code}): {$description}",
                        'company_id' => $this->document->company_id,
                        'document_number' => $this->document->getDocumentNumber(),
                        'duration_ms' => $durationMs,
                        'context' => [
                            'sunat_code' => $code,
                            'sunat_description' => $description,
                            'sunat_notes' => $notes,
                        ],
                    ]);

                    SendWebhookJob::dispatch($this->document, 'document.rejected')->onQueue('webhooks');
                } else {
                    // Other exceptions or codes
                    $this->document->status = 'rejected';
                    $this->document->save();

                    InternLogService::log([
                        'level' => 'warning',
                        'channel' => 'sunat',
                        'event' => 'document.sunat_rejected',
                        'message' => "Comprobante {$this->document->getDocumentNumber()} rechazado por SUNAT ({$code}): {$description}",
                        'company_id' => $this->document->company_id,
                        'document_number' => $this->document->getDocumentNumber(),
                        'duration_ms' => $durationMs,
                        'context' => [
                            'sunat_code' => $code,
                            'sunat_description' => $description,
                        ],
                    ]);

                    SendWebhookJob::dispatch($this->document, 'document.rejected')->onQueue('webhooks');
                }
            } else {
                // SUNAT returned a SOAP fault or transport error
                $error = $result->getError();
                $errorCode = trim((string) ($error?->getCode() ?? ''));
                $errorMessage = $error?->getMessage() ?? 'Error desconocido al comunicar con SUNAT.';

                if ($this->isDefinitiveRejection($errorCode)) {
                    $this->document->update([
                        'status' => 'rejected',
                        'sunat_code' => $errorCode ?: 'UNKNOWN',
                        'sunat_description' => $errorMessage,
                    ]);

                    InternLogService::log([
                        'level' => 'warning',
                        'channel' => 'sunat',
                        'event' => 'document.sunat_rejected',
                        'message' => "Comprobante {$this->document->getDocumentNumber()} rechazado definitivamente ({$errorCode}): {$errorMessage}",
                        'company_id' => $this->document->company_id,
                        'document_number' => $this->document->getDocumentNumber(),
                        'duration_ms' => $durationMs,
                        'context' => [
                            'sunat_code' => $errorCode,
                            'sunat_description' => $errorMessage,
                        ],
                    ]);

                    SendWebhookJob::dispatch($this->document, 'document.rejected')->onQueue('webhooks');
                } else {
                    $this->handleSunatFailure($errorMessage, $errorCode ?: null, $durationMs);
                }
            }
        } catch (Throwable $e) {
            Log::warning("Exception contacting SUNAT for document {$this->document->id}: {$e->getMessage()}");
            $this->handleSunatFailure($e->getMessage(), null, (hrtime(true) - $start) / 1_000_000, $e);
        }
    }

    /**
     * SUNAT error ranges:
     * - 2000–3999: Rechazo tributario definitivo (NO reintentar).
     * - 1033: Comprobante registrado previamente con otros datos (NO reintentar).
     * - 0100–1999 / HTTP / SOAP / red: Excepción temporal (SÍ reintentar).
     */
    private function isDefinitiveRejection(string $code): bool
    {
        if (! preg_match('/\b(\d{4})\b/', $code, $m)) {
            return false;
        }

        $num = (int) $m[1];

        return ($num >= 2000 && $num <= 3999) || $num === 1033;
    }

    private function handleSunatFailure(
        string $errorMessage,
        ?string $errorCode = null,
        ?float $durationMs = null,
        ?Throwable $exception = null
    ): void {
        $this->document->retry_count += 1;
        $this->document->status = 'waiting_sunat';
        if ($errorCode !== null) {
            $this->document->sunat_code = $errorCode;
        }
        $this->document->sunat_description = $errorMessage;

        // Exponential backoff retry delays (1m, 5m, 15m, 1h, 4h)
        $delays = config('factos.retry_delays', [60, 300, 900, 3600, 14400]);
        $attemptIndex = min($this->document->retry_count - 1, count($delays) - 1);
        $secondsDelay = $delays[$attemptIndex];

        $this->document->next_retry_at = now()->addSeconds($secondsDelay);
        $this->document->save();

        InternLogService::log([
            'level' => $exception ? 'error' : 'warning',
            'channel' => 'sunat',
            'event' => $exception ? 'document.sunat_exception' : 'document.sunat_waiting',
            'message' => "Reintento #{$this->document->retry_count} programado para {$this->document->getDocumentNumber()}: {$errorMessage}",
            'company_id' => $this->document->company_id,
            'document_number' => $this->document->getDocumentNumber(),
            'duration_ms' => $durationMs,
            'context' => [
                'sunat_code' => $errorCode,
                'retry_count' => $this->document->retry_count,
                'next_retry_at' => $this->document->next_retry_at?->toIso8601String(),
                'exception' => $exception,
            ],
        ]);

        SendWebhookJob::dispatch($this->document, 'document.waiting')->onQueue('webhooks');
    }
}
