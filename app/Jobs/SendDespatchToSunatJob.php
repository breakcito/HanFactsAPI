<?php

namespace App\Jobs;

use App\Models\Despatch;
use App\Services\Greenter\GreenterService;
use App\Services\InternLogService;
use Carbon\Carbon;
use Greenter\Model\Response\StatusResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SendDespatchToSunatJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public Despatch $despatch
    ) {
        $this->onQueue('sunat');
    }

    public function handle(GreenterService $greenterService): void
    {
        $this->despatch->loadMissing('company');
        $company = $this->despatch->company;

        if (in_array($this->despatch->status, ['accepted', 'voided'])) {
            return;
        }

        $signedXml = $this->despatch->xml_content;
        if (! $signedXml) {
            $disk = config('factos.storage_disk', 'local');
            if ($this->despatch->xml_path && Storage::disk($disk)->exists($this->despatch->xml_path)) {
                $signedXml = Storage::disk($disk)->get($this->despatch->xml_path);
            } else {
                Log::error("Guía XML no encontrado para {$this->despatch->id}");
                $this->despatch->update([
                    'status' => 'failed',
                    'sunat_description' => 'Archivo XML firmado no encontrado.',
                ]);

                InternLogService::log([
                    'level' => 'error',
                    'channel' => 'sunat',
                    'event' => 'despatch.xml_missing',
                    'message' => "XML firmado no encontrado para guía {$this->despatch->getDocumentNumber()}.",
                    'company_id' => $this->despatch->company_id,
                    'document_number' => $this->despatch->getDocumentNumber(),
                ]);

                return;
            }
        }

        $start = hrtime(true);

        try {
            // If already has ticket, verify ticket status
            if ($this->despatch->ticket) {
                $statusResult = ($this->despatch->is_production === $company->is_production)
                    ? $greenterService->checkDespatchTicketStatus($company, $this->despatch->ticket)
                    : $greenterService->checkDespatchTicketStatus($company, $this->despatch->ticket, $this->despatch->is_production);

                $this->handleTicketStatusResult($statusResult, $greenterService, $this->despatch->ticket, (hrtime(true) - $start) / 1_000_000);

                return;
            }

            // Send via modern GRE REST API
            $result = $greenterService->sendSignedDespatchXml($this->despatch, $signedXml);
            $durationMs = (hrtime(true) - $start) / 1_000_000;

            if ($result->isSuccess()) {
                $ticket = $result->getTicket();

                if ($ticket) {
                    $this->despatch->ticket = $ticket;
                    $this->despatch->save();

                    // Immediately query ticket status
                    $statusResult = ($this->despatch->is_production === $company->is_production)
                        ? $greenterService->checkDespatchTicketStatus($company, $ticket)
                        : $greenterService->checkDespatchTicketStatus($company, $ticket, $this->despatch->is_production);

                    $this->handleTicketStatusResult($statusResult, $greenterService, $ticket, (hrtime(true) - $start) / 1_000_000);

                    return;
                }
            }

            // Error devuelto por SUNAT GRE REST API: distinguir rechazo definitivo (2000-3999 / 1033) vs fallo temporal
            $error = $result->getError();
            $code = trim((string) ($error?->getCode() ?? ''));
            $message = $error?->getMessage() ?? 'Error desconocido de SUNAT.';

            if ($this->isDefinitiveRejection($code)) {
                $this->despatch->update([
                    'status' => 'rejected',
                    'sunat_code' => $code ?: 'UNKNOWN',
                    'sunat_description' => $message,
                ]);

                InternLogService::log([
                    'level' => 'warning',
                    'channel' => 'sunat',
                    'event' => 'despatch.sunat_rejected',
                    'message' => "Guía {$this->despatch->getDocumentNumber()} rechazada definitivamente ({$code}): {$message}",
                    'company_id' => $this->despatch->company_id,
                    'document_number' => $this->despatch->getDocumentNumber(),
                    'duration_ms' => $durationMs,
                    'context' => [
                        'sunat_code' => $code,
                        'sunat_description' => $message,
                    ],
                ]);

                SendWebhookJob::dispatch($this->despatch, 'despatch.rejected')->onQueue('webhooks');
            } else {
                $this->handleRetry($message, $code ?: null, $durationMs);
            }
        } catch (Throwable $e) {
            Log::warning("Exception contacting SUNAT GRE for despatch {$this->despatch->id}: {$e->getMessage()}");
            $this->handleRetry('Error de conexión con SUNAT: '.$e->getMessage(), null, (hrtime(true) - $start) / 1_000_000, $e);
        }
    }

    private function handleTicketStatusResult(
        StatusResult $statusResult,
        GreenterService $greenterService,
        ?string $ticket = null,
        ?float $durationMs = null
    ): void {
        if ($statusResult->isSuccess()) {
            $cdrZip = $statusResult->getCdrZip();
            $cdrPath = $cdrZip ? $greenterService->saveCdr($this->despatch, $cdrZip) : null;
            $cdrResponse = $statusResult->getCdrResponse();
            $cdrCode = $cdrResponse ? trim((string) $cdrResponse->getCode()) : '';

            if ($cdrResponse && $cdrCode === '0') {
                $description = $cdrResponse->getDescription() ?? 'Guía aceptada por SUNAT.';
                $this->despatch->update([
                    'status' => 'accepted',
                    'sunat_code' => '0',
                    'sunat_description' => $description,
                    'sunat_notes' => $cdrResponse->getNotes(),
                    'cdr_path' => $cdrPath,
                    'cdr_content' => $cdrZip ? base64_encode($cdrZip) : null,
                ]);

                InternLogService::log([
                    'level' => 'info',
                    'channel' => 'sunat',
                    'event' => 'despatch.sunat_accepted',
                    'message' => "Guía {$this->despatch->getDocumentNumber()} aceptada por SUNAT.",
                    'company_id' => $this->despatch->company_id,
                    'document_number' => $this->despatch->getDocumentNumber(),
                    'duration_ms' => $durationMs,
                    'context' => [
                        'ticket' => $ticket,
                        'sunat_code' => '0',
                        'sunat_description' => $description,
                    ],
                ]);

                SendWebhookJob::dispatch($this->despatch, 'despatch.accepted')->onQueue('webhooks');

                return;
            }

            if ($cdrResponse && is_numeric($cdrCode) && (int) $cdrCode >= 2000) {
                $description = $cdrResponse->getDescription() ?? 'Guía rechazada por SUNAT.';
                $this->despatch->update([
                    'status' => 'rejected',
                    'sunat_code' => $cdrCode,
                    'sunat_description' => $description,
                    'sunat_notes' => $cdrResponse->getNotes(),
                    'cdr_path' => $cdrPath,
                    'cdr_content' => $cdrZip ? base64_encode($cdrZip) : null,
                ]);

                InternLogService::log([
                    'level' => 'warning',
                    'channel' => 'sunat',
                    'event' => 'despatch.sunat_rejected',
                    'message' => "Guía {$this->despatch->getDocumentNumber()} rechazada en CDR ({$cdrCode}): {$description}",
                    'company_id' => $this->despatch->company_id,
                    'document_number' => $this->despatch->getDocumentNumber(),
                    'duration_ms' => $durationMs,
                    'context' => [
                        'ticket' => $ticket,
                        'sunat_code' => $cdrCode,
                        'sunat_description' => $description,
                    ],
                ]);

                SendWebhookJob::dispatch($this->despatch, 'despatch.rejected')->onQueue('webhooks');

                return;
            }

            $this->handleRetry(
                $cdrResponse?->getDescription() ?? 'CDR incompleto o pendiente desde SUNAT.',
                $cdrCode !== '' ? $cdrCode : null,
                $durationMs
            );

            return;
        }

        $statusError = $statusResult->getError();
        $code = trim((string) ($statusError?->getCode() ?: $statusResult->getCode() ?? ''));
        $message = $statusError?->getMessage() ?? 'Error al consultar ticket en SUNAT.';

        if ($code === '98' || $code === '098') {
            $this->handleRetry(
                $ticket ? 'Guía enviada a SUNAT. Ticket en procesamiento: '.$ticket : 'Ticket en proceso en SUNAT.',
                $code,
                $durationMs
            );

            return;
        }

        if ($this->isDefinitiveRejection($code)) {
            $this->despatch->update([
                'status' => 'rejected',
                'sunat_code' => $code ?: 'UNKNOWN',
                'sunat_description' => $message,
            ]);

            InternLogService::log([
                'level' => 'warning',
                'channel' => 'sunat',
                'event' => 'despatch.sunat_rejected',
                'message' => "Guía {$this->despatch->getDocumentNumber()} rechazada por SUNAT ({$code}): {$message}",
                'company_id' => $this->despatch->company_id,
                'document_number' => $this->despatch->getDocumentNumber(),
                'duration_ms' => $durationMs,
                'context' => [
                    'ticket' => $ticket,
                    'sunat_code' => $code,
                    'sunat_description' => $message,
                ],
            ]);

            SendWebhookJob::dispatch($this->despatch, 'despatch.rejected')->onQueue('webhooks');

            return;
        }

        $this->handleRetry($message, $code !== '' ? $code : null, $durationMs);
    }

    private function isDefinitiveRejection(string $code): bool
    {
        if (! preg_match('/\b(\d{4})\b/', $code, $m)) {
            return false;
        }

        $num = (int) $m[1];

        return ($num >= 2000 && $num <= 3999) || $num === 1033;
    }

    private function handleRetry(
        string $errorMessage,
        ?string $errorCode = null,
        ?float $durationMs = null,
        ?Throwable $exception = null
    ): void {
        $retries = $this->despatch->retry_count + 1;
        $delays = config('factos.retry_delays', [60, 300, 900, 3600, 14400]);
        $attemptIndex = min($retries - 1, count($delays) - 1);
        $secondsDelay = $delays[$attemptIndex];

        $update = [
            'status' => 'waiting_sunat',
            'retry_count' => $retries,
            'next_retry_at' => Carbon::now()->addSeconds($secondsDelay),
            'sunat_description' => $errorMessage,
        ];
        if ($errorCode !== null) {
            $update['sunat_code'] = $errorCode;
        }

        $this->despatch->update($update);

        InternLogService::log([
            'level' => $exception ? 'error' : 'warning',
            'channel' => 'sunat',
            'event' => $exception ? 'despatch.sunat_exception' : 'despatch.sunat_waiting',
            'message' => "Reintento #{$retries} programado para guía {$this->despatch->getDocumentNumber()}: {$errorMessage}",
            'company_id' => $this->despatch->company_id,
            'document_number' => $this->despatch->getDocumentNumber(),
            'duration_ms' => $durationMs,
            'context' => [
                'ticket' => $this->despatch->ticket,
                'sunat_code' => $errorCode,
                'retry_count' => $retries,
                'next_retry_at' => $update['next_retry_at']->toIso8601String(),
                'exception' => $exception,
            ],
        ]);

        SendWebhookJob::dispatch($this->despatch, 'despatch.waiting')->onQueue('webhooks');
    }
}
